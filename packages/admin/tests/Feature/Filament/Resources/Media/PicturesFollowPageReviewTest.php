<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\Media\ApplyMediaBatchMetadataAction;
use Capell\Admin\Actions\Media\RepairMediaHealthAction;
use Capell\Admin\Actions\Media\UpdateMediaAction;
use Capell\Admin\Actions\ReplaceMediaFileAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\MediaHealthRepairEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Support\Pages\PagePublishSentinel;
use Capell\Admin\Tests\Support\Models\TeamScopedPanelUser as Person;
use Capell\Core\Enums\PropertyType;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\MediaLinkedInText;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('media');

/*
 * Pictures on live pages follow the same review as the pages: a file visitors see is changed by somebody who may
 * publish where it is shown. These use the roles Capell creates.
 */

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    config(['permission.teams' => true, 'auth.providers.users.model' => Person::class, 'capell.media.model' => Media::class, 'media-library.media_model' => Media::class]);
    resolve(PermissionRegistrar::class)->teams = true;
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    EnsureCapellPermissionsAction::run();
    SeedDefaultRolesAction::run();

    $this->site = Site::factory()->withTranslations()->createOne();
    $this->author = pictureColleague($this->site, 'Ada Author', RolePreset::Author);
    $this->editor = pictureColleague($this->site, 'Ed Editor', RolePreset::Editor);
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
});

function pictureColleague(Site $site, string $name, RolePreset $role): Person
{
    $person = new Person;
    $person->forceFill(['name' => $name, 'email' => fake()->unique()->safeEmail(), 'password' => 'password'])->save();
    $person->assignRoleForSite($site, Role::query()->where('name', $role->roleName())->firstOrFail());

    return $person->refresh();
}

function signInToMedia(Person $person): void
{
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(test()->site->getKey());
    test()->actingAs($person->refresh());
}

function picturePage(bool $isLive): Page
{
    return Page::factory()->site(test()->site)->withTranslations(expectPresent(test()->site->siteDomains->first())->language)
        ->createOne(['name' => fake()->unique()->company(), 'visible_from' => $isLive ? now()->subDay() : PagePublishSentinel::draftValue(), 'visible_until' => null])->refresh();
}

function pictureOn(Page|Site|Layout|Translation $owner, string $collection = 'image'): Media
{
    $media = $owner->addMedia(UploadedFile::fake()->image('hero.jpg', 40, 40))->toMediaCollection($collection);

    return Media::query()->whereKey($media->getKey())->firstOrFail();
}

/** Kept by the test, because the file goes with the upload. */
function newPictureFile(): string
{
    return (test()->newPicture = UploadedFile::fake()->image('new.jpg', 60, 60))->getPathname();
}

function libraryPicture(): Media
{
    return pictureOn(test()->site, 'uploads');
}

/** @return array<string, Closure(bool): Media> a picture for each way a page can use one, live or as a draft */
function picturesOnPages(): array
{
    return [
        "the page's own picture" => static fn (bool $isLive): Media => pictureOn(picturePage($isLive)),
        "the picture of a page's language" => static fn (bool $isLive): Media => pictureOn(picturePage($isLive)->translations()->firstOrFail()),
        'a library picture attached to a page' => static function (bool $isLive): Media {
            $media = libraryPicture();
            AssetAttachment::query()->create(['asset_type' => $media->getMorphClass(), 'asset_id' => (string) $media->getKey(), 'related_type' => (new Page)->getMorphClass(), 'related_id' => (string) picturePage($isLive)->getKey(), 'order' => 1]);

            return $media;
        },
        'a library picture in a page property' => static function (bool $isLive): Media {
            $media = libraryPicture();
            $page = picturePage($isLive);
            $definition = PropertyDefinition::factory()->create(['type' => PropertyType::Media]);
            BlueprintPropertySet::factory()->create(['blueprint_id' => $page->blueprint_id, 'property_set_id' => $definition->property_set_id]);
            PagePropertyValue::factory()->create(['site_id' => $page->site_id, 'page_id' => $page->id, 'property_definition_id' => $definition->id, 'translation_id' => null, 'value_text' => null, 'media_id' => $media->id]);

            return $media;
        },
        'a library picture a package records on a page' => static function (bool $isLive): Media {
            $media = libraryPicture();
            $page = picturePage($isLive);
            ContentGraphEdge::query()->create(['source_type' => Page::class, 'source_id' => $page->getKey(), 'target_type' => Media::class, 'target_id' => $media->getKey(), 'kind' => 'uses_media', 'strength' => 'strong', 'source_package' => 'acme/gallery', 'site_id' => $page->site_id]);

            return $media;
        },
    ];
}

/** @return array<string, mixed> what visitors get of a picture */
function pictureAsVisitorsSeeIt(Media $media): array
{
    $stored = Media::query()->withTrashed()->whereKey($media->getKey())->firstOrFail();

    return [
        ...collect($stored->getAttributes())->only(['name', 'file_name', 'custom_properties', 'model_type', 'model_id', 'collection_name', 'deleted_at'])->all(),
        'file' => md5((string) Storage::disk($stored->disk)->get($stored->getPathRelativeToRoot())),
        'words' => $stored->translations()->toBase()->get(['title', 'meta'])->map(static fn (object $row): array => (array) $row)->all(),
    ];
}

/** @return array<string, Closure(Media): mixed> every change to a picture, on the screens and past them */
function changesToAPicture(): array
{
    $form = static fn (Media $media): array => ['name' => 'New name', 'focal_point_x' => 10, 'focal_point_y' => 90, 'crop_presets' => [], 'translations' => []];
    $language = static fn (): int => (int) Language::query()->orderByDesc('default')->ordered()->value('id');

    return [
        'replace the file from the list' => static fn (Media $media): mixed => Livewire::test(ListMedia::class)->callTableAction('replace-file', $media, data: ['replacement' => [UploadedFile::fake()->image('new.jpg', 60, 60)]]),
        'replace the file past the list' => static fn (Media $media): mixed => ReplaceMediaFileAction::run($media, newPictureFile()),
        'save the edit form' => static fn (Media $media): mixed => Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])->set('data.name', 'New name')->set('data.primary.meta.alt', 'New alt')->call('save'),
        'save the edit form past its screen' => static fn (Media $media): mixed => UpdateMediaAction::run($media, $form($media)),
        'set alt text for the selected files' => static fn (Media $media): mixed => ApplyMediaBatchMetadataAction::run([(int) $media->getKey()], null, 'New alt', null),
        'set the credit of the selected files' => static fn (Media $media): mixed => Livewire::test(ListMedia::class)->callTableBulkAction('set-media-details', [$media], data: ['alt' => null, 'credit' => 'New credit']),
        'write its words directly' => static fn (Media $media): mixed => $media->translations()->firstOrNew(['language_id' => $language()])->forceFill(['title' => 'New title', 'meta' => ['alt' => 'New alt']])->save(),
        'move its focus point' => static fn (Media $media): mixed => $media->setFocalPoint(5, 5)->save(),
        'change its address' => static fn (Media $media): mixed => $media->forceFill(['file_name' => 'other.jpg'])->save(),
        'move it to another record' => static fn (Media $media): mixed => $media->forceFill(['model_type' => test()->site->getMorphClass(), 'model_id' => test()->site->getKey(), 'collection_name' => 'uploads'])->save(),
        'delete it' => static fn (Media $media): mixed => $media->delete(),
        'delete it for good' => static fn (Media $media): mixed => $media->forceDelete(),
    ];
}

function attemptPictureChange(Closure $change): void
{
    try {
        $change();
    } catch (AuthorizationException) {
        // Refused outright, as a route that skips the screens should be.
    }
}

it('keeps a picture visitors see as it is, however an author changes it', function (string $change): void {
    $media = picturesOnPages()["the page's own picture"](true);
    $media->translations()->create(['language_id' => Language::query()->value('id'), 'title' => 'The shop', 'meta' => ['alt' => 'The shop front']]);
    $before = pictureAsVisitorsSeeIt($media);
    signInToMedia($this->author);

    attemptPictureChange(fn (): mixed => changesToAPicture()[$change]($media));

    expect(pictureAsVisitorsSeeIt($media))->toBe($before);
})->with(fn (): array => array_keys(changesToAPicture()));

it('refuses a new file before anything is written over the one visitors get', function (): void {
    $media = pictureOn(picturePage(true));
    $path = Storage::disk($media->disk)->path($media->getPathRelativeToRoot());
    touch($path, $written = now()->subHour()->getTimestamp());
    signInToMedia($this->author);

    expect(fn (): mixed => ReplaceMediaFileAction::run($media, newPictureFile()))->toThrow(AuthorizationException::class);
    clearstatcache();
    expect(filemtime($path))->toBe($written);
});

it('lets an editor make each of those changes to the same picture', function (string $change): void {
    $media = picturesOnPages()["the page's own picture"](true);
    $before = pictureAsVisitorsSeeIt($media);
    signInToMedia($this->editor);

    changesToAPicture()[$change]($media);

    expect(Media::query()->withTrashed()->find($media->getKey()) === null || pictureAsVisitorsSeeIt($media) !== $before)->toBeTrue();
})->with(fn (): array => array_keys(changesToAPicture()));

it('follows the review wherever a page uses the picture, and lets an author change it while only a draft does', function (string $use): void {
    [$onLivePage, $onDraft] = [picturesOnPages()[$use](true), picturesOnPages()[$use](false)];
    signInToMedia($this->author);

    expect(Gate::allows('update', $onLivePage))->toBeFalse()
        ->and(Gate::allows('update', $onDraft))->toBeTrue()
        ->and(ApplyMediaBatchMetadataAction::run([(int) $onLivePage->getKey(), (int) $onDraft->getKey()], null, 'A description', null))->toBe(1)
        ->and(fn (): mixed => $onLivePage->setFocalPoint(5, 5)->save())->toThrow(AuthorizationException::class);

    ReplaceMediaFileAction::run($onDraft, newPictureFile());
    expect($onDraft->fresh()?->getCustomProperty('replaced_at'))->not->toBeNull();

    signInToMedia($this->editor);
    expect(Gate::allows('update', $onLivePage))->toBeTrue();
})->with(fn (): array => array_keys(picturesOnPages()));

it('counts a picture a draft and a live page share as one visitors see', function (): void {
    $media = picturesOnPages()['a library picture attached to a page'](false);
    AssetAttachment::query()->create(['asset_type' => $media->getMorphClass(), 'asset_id' => (string) $media->getKey(), 'related_type' => (new Page)->getMorphClass(), 'related_id' => (string) picturePage(true)->getKey(), 'order' => 1]);
    signInToMedia($this->author);

    expect(Gate::allows('update', $media))->toBeFalse();
});

it("keeps the site's own pictures and those of a layout with people who may publish or change that part", function (Closure $picture): void {
    $media = $picture();
    signInToMedia($this->author);
    expect(Gate::allows('update', $media))->toBeFalse()
        ->and(fn (): mixed => $media->update(['name' => 'New name']))->toThrow(AuthorizationException::class);

    signInToMedia($this->editor);
    expect(Gate::allows('update', $media))->toBeTrue();
})->with([
    'the logo of the site' => fn (): Media => pictureOn(test()->site, 'logo'),
    'a picture of a layout on the site' => fn (): Media => pictureOn(Layout::factory()->site(test()->site)->createOne()),
]);

it('lets a role that may change the site, but not publish pages, change its logo', function (): void {
    $role = Role::query()->create(['name' => 'site-keeper', 'guard_name' => 'web']);
    $role->givePermissionTo(...array_map(static fn (string $right): string => Permission::findOrCreate($right, 'web')->name, ['Update:Site', 'View:Site', 'View:Media', 'Update:Media']));

    $keeper = pictureColleague($this->site, 'Kim Keeper', RolePreset::Author);
    $keeper->assignRoleForSite($this->site, $role);
    [$logo, $onPage] = [pictureOn($this->site, 'logo'), pictureOn(picturePage(true))];
    signInToMedia($keeper);

    expect(Gate::allows('update', $logo))->toBeTrue()
        ->and(Gate::allows('update', $onPage))->toBeFalse();
});

it('lets an author upload to the library and put a picture on a draft, and not on a live page', function (): void {
    [$draft, $live] = [picturePage(false), picturePage(true)];
    signInToMedia($this->author);

    expect(libraryPicture()->exists)->toBeTrue()
        ->and(pictureOn($draft)->exists)->toBeTrue()
        ->and(fn (): Media => pictureOn($live))->toThrow(AuthorizationException::class)
        ->and($live->media()->count())->toBe(0);
});

it("keeps the file behind a link pasted into a live page's words, and not one only a draft links to", function (): void {
    [$linkedLive, $linkedDraft, $inSettings] = [libraryPicture(), libraryPicture(), libraryPicture()];
    picturePage(true)->translations()->firstOrFail()->update(['content' => '<p><img src="' . $linkedLive->getUrl() . '"></p>']);
    picturePage(false)->translations()->firstOrFail()->update(['content' => '<p><img src="' . $linkedDraft->getUrl() . '"></p>']);
    $this->site->update(['meta' => [...(array) $this->site->meta, 'footer' => $inSettings->getUrl()]]);
    signInToMedia($this->author);
    $replacement = newPictureFile();

    expect(fn (): mixed => ReplaceMediaFileAction::run($linkedLive, $replacement))->toThrow(AuthorizationException::class)
        ->and(fn (): mixed => $linkedLive->delete())->toThrow(AuthorizationException::class)
        ->and(fn (): mixed => ReplaceMediaFileAction::run($inSettings, $replacement))->toThrow(AuthorizationException::class);

    ReplaceMediaFileAction::run($linkedDraft, newPictureFile());
    expect($linkedDraft->fresh()?->getCustomProperty('replaced_at'))->not->toBeNull()
        ->and(iterator_to_array(MediaLinkedInText::recordsLinkingTo($linkedDraft), false))->toHaveCount(1);
});

it('opens the file for reading and names the people who can change it', function (): void {
    $media = pictureOn(picturePage(true));
    signInToMedia($this->author);
    $sentence = __('capell-admin::media.review_ask', ['people' => 'Ed Editor']);

    Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])
        ->assertSuccessful()
        ->assertSee($sentence)
        ->assertFormFieldIsDisabled('name')
        ->assertActionDoesNotExist('save');

    Livewire::test(ListMedia::class)
        ->assertTableActionVisible('replace-file', $media)
        ->assertTableActionDisabled('replace-file', $media)
        ->mountTableAction('preview', $media)
        ->assertSee($sentence);

    Livewire::test(ListMedia::class)
        ->callTableBulkAction('set-media-details', [$media], data: ['alt' => 'New alt', 'credit' => null])
        ->assertNotified();

    signInToMedia($this->editor);
    Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])->assertDontSee(__('capell-admin::media.review_title'))->assertFormFieldIsEnabled('name');
    Livewire::test(ListMedia::class)->assertTableActionEnabled('replace-file', $media);
});

it('says why a selected file was left as it is', function (): void {
    $onLivePage = pictureOn(picturePage(true));
    $onDraft = pictureOn(picturePage(false));
    signInToMedia($this->author);

    $result = RepairMediaHealthAction::run(Media::query()->whereKey([$onLivePage->getKey(), $onDraft->getKey()])->get(), $this->author, MediaHealthRepairEnum::MarkDecorative);

    expect(collect($result->skipped)->firstWhere('id', $onLivePage->getKey())['reason'])->toBe('needs_review')
        ->and(collect($result->skipped)->firstWhere('id', $onDraft->getKey())['reason'])->not->toBe('needs_review');
});

it('says where a picture is used to somebody who may delete files and not publish', function (): void {
    $onLivePage = pictureOn(picturePage(true));
    signInToMedia($this->author);
    $this->author->givePermissionTo(Permission::findOrCreate(ResourceEnum::Media->permission('delete'), 'web'));
    signInToMedia($this->author);

    Livewire::test(ListMedia::class)->callTableBulkAction('delete-unused-media', [$onLivePage]);

    expect((string) FilamentNotificationSnapshots::pull()->first()?->getBody())
        ->toContain($onLivePage->name)
        ->toContain('Used on 1 page')
        ->and($onLivePage->refresh()->trashed())->toBeFalse();
});

it('asks who may change each file once, however many buttons the list draws', function (RolePreset $role): void {
    pictureOn(picturePage(true));
    signInToMedia($role === RolePreset::Author ? $this->author : $this->editor);
    $queries = static function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->get(MediaResource::getUrl())->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries();
    $one = $queries();
    auth()->logout();
    foreach (range(1, 4) as $_) {
        pictureOn(picturePage(true));
    }

    signInToMedia($role === RolePreset::Author ? $this->author : $this->editor);
    $queries();

    expect(($queries() - $one) / 4)->toBeLessThanOrEqual(80.0);
})->with([RolePreset::Author, RolePreset::Editor]);
