<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\DeleteMediaAction;
use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Admin\Filament\Components\Forms\PictureFromMediaSelect;
use Capell\Admin\Filament\Configurators\Pages\DefaultPageConfigurator;
use Capell\Admin\Filament\Configurators\Pages\LandingPageConfigurator;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Filament\Resources\Media\Tables\PicturePickerTable;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Activity\Readable\ChangedValue;
use Capell\Admin\Tests\Fixtures\QuickPageForm;
use Capell\Core\EventSourcing\Rollback\Actions\ApplyRollbackAction;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\PictureInMedia;
use Capell\Core\Tests\Support\Media\LibraryPicture;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\TableSelect\Livewire\TableSelectLivewireComponent;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    $this->actingAsAdmin();
    Storage::fake('public');
    config()->set('filesystems.disks.public.visibility', 'public');
    $this->site = Site::factory()->withTranslations()->createOne();
    $this->page = Page::factory()->site($this->site)->withTranslations()->createOne(['name' => 'Visit us']);
    $this->picture = keepInMedia($this->site, 'Harbour');
});

function keepInMedia(Site $site, string $name): Media
{
    $added = $site->addMedia(UploadedFile::fake()->image('file.jpg', 900, 600))->usingName($name)->toMediaCollection('uploads', 'public');

    return Media::query()->whereKey($added->getKey())->firstOrFail();
}

function openPage(?Page $page = null): Testable
{
    return Livewire::test(EditPage::class, ['record' => ($page ?? test()->page)->getRouteKey()]);
}

function choosePageFromMedia(Media $picture, ?Page $page = null): Testable
{
    return openPage($page)
        ->fillForm(['meta.image_source.type' => 'media', 'meta.image_source_choosing' => true])
        ->fillForm(['meta.image_media_id' => $picture->getKey()]);
}

function pictureOf(Page $page): ?int
{
    return Page::query()->findOrFail($page->getKey())->image?->getKey();
}

/** Where the window for the page's picture is opened from. */
function pictureField(Testable $screen, string $name = 'meta.image_media_id'): PictureFromMediaSelect
{
    $field = $screen->instance()->getSchema('form')?->getFlatFields(withHidden: true)[$name] ?? null;
    throw_unless($field instanceof PictureFromMediaSelect, RuntimeException::class, 'This form offers no picture from Media.');

    return $field;
}

/** @param  array<string, mixed>  $choice */
function useInWindow(Testable $screen, array $choice): Testable
{
    return $screen->callAction(TestAction::make('select')->schemaComponent(pictureField($screen)->getKey(isAbsolute: false)), $choice);
}

/** The list in the window, for a page of the site. */
function pictureWindow(?Site $site = null, string $search = ''): Testable
{
    $window = Livewire::test(TableSelectLivewireComponent::class, [
        'tableConfiguration' => base64_encode(PicturePickerTable::class),
        'tableArguments' => ['siteId' => ($site ?? test()->site)->getKey()],
    ]);

    return $search === '' ? $window : $window->searchTable($search);
}

it('puts a picture of Media on a page without a copy, and keeps it when the page is saved again', function (): void {
    $files = Media::query()->count();

    choosePageFromMedia($this->picture)->call('save')->assertHasNoFormErrors();
    expect(pictureOf($this->page))->toBe($this->picture->id);

    openPage()->assertSee($this->picture->refresh()->getAvailableUrl(['small']))->call('save')->assertHasNoFormErrors();
    expect(pictureOf($this->page))->toBe($this->picture->id)
        ->and(Media::query()->count())->toBe($files);
});

it('offers to change a picture as soon as it is chosen, and to choose one as soon as it is taken off', function (): void {
    $button = fn (Testable $screen): string => strip_tags(Str::after($screen->html(), 'class="capell-picture-from-media-actions"'));
    $change = (string) __('capell-admin::button.change');

    $screen = useInWindow(openPage()->set('data.meta.image_source_choosing', true), ['selection' => $this->picture->getKey()]);
    expect(Str::before($button($screen), (string) __('capell-admin::button.remove')))->toContain($change);

    $screen->callAction(TestAction::make('takeOff')->schemaComponent(pictureField($screen)->getKey(isAbsolute: false)))
        ->set('data.meta.image_source_choosing', true);
    expect(Str::before($button($screen), '</div>'))->toContain((string) __('capell-admin::media_usage.from_media_placeholder'));
});

it('offers the pictures of the page’s own site only, and finds them by name', function (): void {
    keepInMedia($this->site, 'Market');
    keepInMedia(Site::factory()->createOne(), 'Theirs');
    config()->set('filesystems.disks.closed', ['driver' => 'local', 'root' => storage_path('app/closed')]);
    keepInMedia($this->site, 'Private')->forceFill(['disk' => 'closed'])->saveQuietly();

    pictureWindow()->assertSee(['Harbour', 'Market'])->assertDontSee(['Theirs', 'Private']);
    pictureWindow(search: 'ark')->assertSee('Market')->assertDontSee('Harbour');
    pictureWindow(search: 'Theirs')->assertDontSee(['Harbour', 'Market'])->assertCountTableRecords(0);
    pictureWindow(search: '%')->assertDontSee(['Harbour', 'Market']);
});

it('refuses the number of another site’s picture, also when the field is not shown', function (): void {
    $theirs = keepInMedia(Site::factory()->createOne(), 'Theirs');

    choosePageFromMedia($theirs)->call('save');
    expect(PictureInMedia::namedBy($this->page->refresh()))->toBeNull();

    openPage()->set('data.meta.image_media_id', $theirs->id)->set('data.meta.image_source_choosing', false)->call('save');
    expect(PictureInMedia::namedBy($this->page->refresh()))->toBeNull()
        ->and(pictureOf($this->page))->toBeNull();
});

it('takes the picture off one page and leaves the other', function (): void {
    $other = Page::factory()->site($this->site)->withTranslations()->createOne();
    choosePageFromMedia($this->picture)->call('save')->assertHasNoFormErrors();
    choosePageFromMedia($this->picture, $other)->call('save')->assertHasNoFormErrors();

    openPage()->fillForm(['meta.image_media_id' => null])->call('save')->assertHasNoFormErrors();

    expect(pictureOf($this->page))->toBeNull()
        ->and(PictureInMedia::namedBy($this->page->refresh()))->toBeNull()
        ->and(pictureOf($other))->toBe($this->picture->id)
        ->and($this->picture->refresh()->trashed())->toBeFalse();
});

it('no longer uses the picture once a link takes its place', function (): void {
    choosePageFromMedia($this->picture)->call('save')->assertHasNoFormErrors();

    openPage()->fillForm(['meta.image_source.type' => 'url', 'meta.image_source.url' => 'https://images.unsplash.com/example.jpg'])
        ->call('save')->assertHasNoFormErrors();
    defer()->invoke();

    expect(PictureInMedia::namedBy($this->page->refresh()))->toBeNull()
        ->and(DeleteMediaAction::run($this->picture))->toBeNull();
});

it('keeps the page’s own upload while a picture of Media takes its place', function (): void {
    $added = $this->page->addMedia(UploadedFile::fake()->image('own.jpg', 90, 60))->toMediaCollection('image', 'public');

    choosePageFromMedia($this->picture)->call('save')->assertHasNoFormErrors();
    expect(pictureOf($this->page))->toBe($this->picture->id)
        ->and(Media::query()->whereKey($added->getKey())->exists())->toBeTrue();

    openPage()->fillForm(['meta.image_media_id' => null])->call('save')->assertHasNoFormErrors();
    expect(pictureOf($this->page))->toBe($added->getKey());
});

it('says in Media where the picture is used, and refuses to delete it', function (): void {
    choosePageFromMedia($this->picture)->call('save')->assertHasNoFormErrors();
    defer()->invoke();

    Livewire::test(ListMedia::class)
        ->assertTableActionDisabled('delete-media', $this->picture)
        ->filterTable('tracked_use', 'unused')->assertCanNotSeeTableRecords([$this->picture])
        ->filterTable('tracked_use', 'used')->assertCanSeeTableRecords([$this->picture]);
    Livewire::test(EditMedia::class, ['record' => $this->picture->getKey()])
        ->assertActionDisabled('delete-media')
        ->assertSee('Visit us');

    expect(DeleteMediaAction::run($this->picture)?->total())->toBe(1)
        ->and($this->picture->refresh()->trashed())->toBeFalse();
});

it('lets a picture go once the page that showed it is deleted for good, with the pages beneath it', function (): void {
    $beneath = Page::factory()->site($this->site)->parent($this->page)->withTranslations()->createOne();
    choosePageFromMedia($this->picture)->call('save')->assertHasNoFormErrors();
    choosePageFromMedia($this->picture, $beneath)->call('save')->assertHasNoFormErrors();
    defer()->invoke();
    expect(DeleteMediaAction::run($this->picture)?->preventsDeletion())->toBeTrue();

    $this->page->refresh()->forceDelete();
    defer()->invoke();

    expect(Page::query()->withTrashed()->whereKey([$this->page->id, $beneath->id])->exists())->toBeFalse()
        ->and(DeleteMediaAction::run($this->picture))->toBeNull()
        ->and(Media::query()->whereKey($this->picture->id)->exists())->toBeFalse();
});

it('keeps the picture of a page that is only in the trash, so that the page comes back with it', function (): void {
    choosePageFromMedia($this->picture)->call('save')->assertHasNoFormErrors();
    defer()->invoke();

    $this->page->refresh()->delete();
    defer()->invoke();

    expect(DeleteMediaAction::run($this->picture)?->preventsDeletion())->toBeTrue()
        ->and(Media::query()->whereKey($this->picture->id)->exists())->toBeTrue();

    Page::query()->onlyTrashed()->whereKey($this->page->id)->sole()->restore();

    expect(pictureOf($this->page))->toBe($this->picture->id);
});

it('refuses to delete a picture that only a draft of a page names', function (): void {
    PageDraft::query()->forceCreate([
        'site_id' => $this->site->id, 'record_type' => $this->page->getMorphClass(), 'record_id' => $this->page->id,
        'revision' => (string) Str::uuid(), 'saved_at' => now(),
        'parts' => ['form' => ['meta' => ['image_media_id' => $this->picture->id]]],
    ]);

    $use = DeleteMediaAction::run($this->picture);

    expect(array_column($use->places ?? [], 'title'))->toBe(['Visit us'])
        ->and($this->picture->refresh()->trashed())->toBeFalse();
});

it('shows the same picture on a copy of the page, and brings it along to another site', function (): void {
    $other = Site::factory()->withTranslations()->createOne();
    choosePageFromMedia($this->picture)->call('save')->assertHasNoFormErrors();

    $copy = ReplicatePageAction::run($this->page->refresh());
    $elsewhere = ReplicatePageAction::run($this->page->refresh(), ['site_id' => $other->id, 'parent_id' => null]);

    expect(pictureOf($copy))->toBe($this->picture->id);
    $brought = Page::query()->findOrFail($elsewhere->getKey())->image;
    expect($brought instanceof Media && PictureInMedia::belongsTo($brought, $other->id))->toBeTrue();

    $copy->refresh()->update(['meta' => []]);
    expect(pictureOf($this->page))->toBe($this->picture->id);
});

it('shows the picture an older version had when that version is restored', function (): void {
    $second = keepInMedia($this->site, 'Market');
    choosePageFromMedia($this->picture)->call('save')->assertHasNoFormErrors();
    $version = resolve(RollbackService::class)->currentVersion((string) $this->page->refresh()->uuid);
    choosePageFromMedia($second)->call('save')->assertHasNoFormErrors();
    expect(pictureOf($this->page))->toBe($second->id);

    ApplyRollbackAction::run($this->page->refresh(), $version);

    expect(pictureOf($this->page))->toBe($this->picture->id);
});

it('names the picture of Media in the history, never one of a package with the same number', function (): void {
    LibraryPicture::install();

    while ((int) LibraryPicture::query()->max('id') < $this->picture->id) {
        LibraryPicture::query()->create(['path' => 'of-the-package.jpg', 'name' => 'Of the package']);
    }

    foreach (['meta.image_media_id', 'meta.logo_media_id', 'meta.logo_inverted_media_id'] as $setting) {
        expect(resolve(ChangedValue::class)->text($setting, $this->picture->id))->toBe('Harbour');
    }
});

it('shows each offered picture beside its name, and never runs what somebody put in a name', function (): void {
    $this->picture->update(['name' => 'Harbour <img src=x onerror=alert(1)>']);

    pictureWindow()->assertSee($this->picture->refresh()->getAvailableUrl(['small', 'thumbnail']))->assertDontSee('<img src=x', false);
    choosePageFromMedia($this->picture)->assertSee('Harbour <img src=x onerror=alert(1)>')->assertDontSee('<img src=x', false);
});

it('takes a card chosen in the window, and refuses one of another site there', function (): void {
    $theirs = keepInMedia(Site::factory()->createOne(), 'Theirs');
    $screen = openPage()->fillForm(['meta.image_source.type' => 'media', 'meta.image_source_choosing' => true]);

    useInWindow($screen, ['selection' => $theirs->id])->assertHasActionErrors(['selection']);
    expect(pictureOf($this->page))->toBeNull();

    $screen = openPage()->fillForm(['meta.image_source.type' => 'media', 'meta.image_source_choosing' => true]);
    useInWindow($screen, ['selection' => $this->picture->id])->assertHasNoActionErrors()->call('save')->assertHasNoFormErrors();

    expect(pictureOf($this->page))->toBe($this->picture->id);
});

it('chooses in the short form of a page too, keeps what that form does not show, and takes the picture off again', function (string $configurator): void {
    $this->page->update(['meta' => ['hide_from_menu' => true]]);
    $form = fn (): Testable => Livewire::test(QuickPageForm::class, ['record' => $this->page->refresh(), 'configurator' => $configurator]);

    useInWindow($form()->set('data.meta.image_source_choosing', true), ['selection' => $this->picture->id])
        ->assertHasNoActionErrors()->call('save')->assertHasNoErrors();
    expect(pictureOf($this->page))->toBe($this->picture->id)->and(data_get($this->page->refresh()->meta, 'hide_from_menu'))->toBeTrue();

    $screen = $form();
    $screen->callAction(TestAction::make('takeOff')->schemaComponent(pictureField($screen)->getKey(isAbsolute: false)))->call('save')->assertHasNoErrors();
    expect(pictureOf($this->page))->toBeNull()->and(data_get($this->page->refresh()->meta, 'hide_from_menu'))->toBeTrue();
})->with(['a page' => [DefaultPageConfigurator::class], 'a landing page' => [LandingPageConfigurator::class]]);
