<?php

declare(strict_types=1);

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Components\Forms\PictureFromMediaSelect;
use Capell\Admin\Filament\Resources\Media\Tables\PicturePickerTable;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TableSelect\Livewire\TableSelectLivewireComponent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    $this->actingAsAdmin();
    // Uploads must commit independently of the test harness rollback.
    DB::commit();
    Storage::fake('local');
    Storage::fake('public');
    config()->set('filesystems.disks.public.visibility', 'public');
    $this->site = Site::factory()->withTranslations()->createOne();
    $this->page = Page::factory()->site($this->site)->withTranslations()->createOne();
});

function pageChoosing(): Testable
{
    return Livewire::test(EditPage::class, ['record' => test()->page->getRouteKey()])
        ->fillForm(['meta.image_source.type' => 'media', 'meta.image_source_choosing' => true]);
}

function theWindow(Testable $screen): TestAction
{
    $field = $screen->instance()->getSchema('form')?->getFlatFields(withHidden: true)['meta.image_media_id'] ?? null;
    throw_unless($field instanceof PictureFromMediaSelect, RuntimeException::class, 'The page offers no picture from Media.');

    return TestAction::make('select')->schemaComponent(Str::after((string) $field->getKey(), 'form.'));
}

/** @return list<string> what there is to choose with in the open window */
function offeredInWindow(Testable $screen): array
{
    return array_map(strval(...), array_keys($screen->instance()->getSchema('mountedActionSchema0')?->getFlatFields() ?? []));
}

/** @param  list<string>  $mediaRights */
function actingAsEditorOf(Site $site, array $mediaRights): void
{
    $names = [
        ...array_map(ResourceEnum::Page->permission(...), ['view_any', 'view', 'update']),
        ...array_map(ResourceEnum::Media->permission(...), $mediaRights),
    ];
    $user = test()->createUserWithPermission(array_map(static fn (string $name): Spatie\Permission\Contracts\Permission => Permission::findOrCreate($name, 'web'), $names));
    $user->assignedSiteIds = collect([$site->getKey()]);

    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->actingAs($user);
}

it('adds an uploaded picture to Media at once, and to the page when it is saved', function (): void {
    config()->set('files.max_upload_mb', 1);
    $screen = pageChoosing();
    $screen->mountAction(theWindow($screen))->assertSee('1 MB')->unmountAction();
    $screen->callAction(theWindow($screen), ['file' => UploadedFile::fake()->image('harbour.jpg', 800, 600)])->assertHasNoActionErrors();

    $added = $this->site->getMedia('uploads');
    expect($added)->toHaveCount(1)
        ->and(Page::query()->findOrFail($this->page->id)->image)->toBeNull();

    // The page is saved inside the harness's transaction again, as in the other tests of this form.
    DB::beginTransaction();
    $screen->call('save')->assertHasNoFormErrors();
    DB::commit();
    expect(Page::query()->findOrFail($this->page->id)->image?->getKey())->toBe($added->first()?->getKey())
        ->and(Media::query()->count())->toBe(1);
});

it('keeps the window open with the reason when an upload fails, and the field as it was', function (): void {
    $fail = true;
    Media::creating(static function () use (&$fail): void {
        throw_if($fail, RuntimeException::class, 'Storage failed at /private/secret-path');
    });
    $screen = pageChoosing();
    $screen->callAction(theWindow($screen), ['file' => UploadedFile::fake()->image('harbour.jpg', 800, 600)])
        ->assertHasActionErrors(['file'])->assertActionMounted(theWindow($screen))->assertDontSee('secret-path');

    expect($screen->get('data.meta.image_media_id'))->toBeNull()->and(Media::query()->count())->toBe(0);

    $fail = false;
    $screen->callMountedAction()->assertHasNoActionErrors();
    expect(Media::query()->count())->toBe(1)->and($screen->get('data.meta.image_media_id'))->not->toBeNull();
});

it('asks for a picture when neither a card nor a file is chosen', function (): void {
    $screen = pageChoosing();

    $screen->callAction(theWindow($screen), ['selection' => null])->assertHasActionErrors(['selection']);
});

it('shows a new upload as the one that is chosen, and says that it is not in Media yet', function (): void {
    $this->site->addMedia(UploadedFile::fake()->image('file.jpg', 90, 60))->usingName('Lighthouse')->toMediaCollection('uploads', 'public');
    $screen = pageChoosing();
    $screen->mountAction(theWindow($screen))->assertMountedActionModalDontSee('at once');
    expect(offeredInWindow($screen))->toContain('file', 'selection');

    $screen->setActionData(['file' => UploadedFile::fake()->image('harbour.jpg', 800, 600)]);
    expect(offeredInWindow($screen))->toContain('file')->not->toContain('selection')
        ->and($this->site->getMedia('uploads'))->toHaveCount(1);

    // Taken away again, the pictures of Media are back.
    $screen->setActionData(['file' => null]);
    expect(offeredInWindow($screen))->toContain('selection');
});

it('draws the window anew when the cross on an upload is pressed, so that the pictures of Media are back in sight', function (): void {
    $screen = pageChoosing();
    $screen->mountAction(theWindow($screen))->setActionData(['file' => UploadedFile::fake()->image('harbour.jpg', 800, 600)]);
    $chosen = (string) __('capell-admin::media_usage.picker_new_chosen');
    expect(implode('', $screen->effects['partials'] ?? []))->toContain($chosen);

    $file = array_key_first((array) $screen->get('mountedActions.0.data.file'));
    $screen->call('callSchemaComponentMethod', 'mountedActionSchema0.file', 'removeUploadedFile', ['fileKey' => $file]);

    expect(offeredInWindow($screen))->toContain('selection')
        ->and(implode('', $screen->effects['partials'] ?? []))->not->toBeEmpty()->not->toContain($chosen);
});

it('uploads to the record itself as soon as no site is chosen in the form, whatever is stored still', function (): void {
    pageChoosing()->assertFormFieldVisible('meta.image_media_id')
        ->set('data.site_id', null)
        ->assertFormFieldHidden('meta.image_media_id')
        ->assertFormFieldVisible('image');
});

it('takes the red line away once a picture is chosen', function (): void {
    $picture = $this->site->addMedia(UploadedFile::fake()->image('file.jpg', 90, 60))->toMediaCollection('uploads', 'public');
    $screen = pageChoosing();
    $screen->callAction(theWindow($screen), ['selection' => null])->assertHasActionErrors(['selection']);

    $screen->setActionData(['selection' => $picture->getKey()])->assertHasNoActionErrors();
});

it('offers the window to who may see Media, and the upload in it to who may add to Media', function (): void {
    actingAsEditorOf($this->site, ['view_any', 'create']);
    $screen = pageChoosing();
    $screen->callAction(theWindow($screen), ['file' => UploadedFile::fake()->image('harbour.jpg', 80, 60)])->assertHasNoActionErrors();
    expect(Media::query()->count())->toBe(1);

    actingAsEditorOf($this->site, ['view_any']);
    $screen = pageChoosing();
    $screen->callAction(theWindow($screen), ['file' => UploadedFile::fake()->image('second.jpg', 80, 60)]);
    expect(Media::query()->count())->toBe(1)->and($screen->get('data.meta.image_media_id'))->toBeNull();

    // Then the page only takes an upload of its own, as it always did.
    actingAsEditorOf($this->site, []);
    pageChoosing()->assertFormFieldHidden('meta.image_media_id')->assertFormFieldVisible('image');
});

it('shows an editor of one site nothing of another, whatever site is asked for', function (): void {
    $other = Site::factory()->createOne();
    $theirs = $other->addMedia(UploadedFile::fake()->image('file.jpg', 90, 60))->usingName('Theirs')->toMediaCollection('uploads', 'public');
    $list = static fn (Site $site): Testable => Livewire::test(TableSelectLivewireComponent::class, [
        'tableConfiguration' => base64_encode(PicturePickerTable::class), 'tableArguments' => ['siteId' => $site->id],
    ]);
    $list($other)->assertSee('Theirs');

    actingAsEditorOf($this->site, ['view_any', 'create']);
    $list($other)->assertDontSee('Theirs');
    $list($this->site)->assertDontSee('Theirs');

    $screen = pageChoosing();
    $screen->callAction(theWindow($screen), ['selection' => $theirs->getKey()])->assertHasActionErrors(['selection']);
    $screen->set('data.meta.image_media_id', $theirs->getKey())->call('save');
    expect(Page::query()->findOrFail($this->page->id)->image)->toBeNull();
});
