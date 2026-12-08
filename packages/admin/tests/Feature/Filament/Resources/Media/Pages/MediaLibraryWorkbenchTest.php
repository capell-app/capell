<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\CreateExternalVideoMediaAction;
use Capell\Admin\Enums\TableLayoutEnum;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Support\Preferences\AdminUserPreferenceStore;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('media');

beforeEach(function (): void {
    test()->actingAsAdmin();
    // Uploads must commit independently of the test harness rollback.
    DB::commit();

    Storage::fake('local');
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
});

function workbenchFileVideo(Site $site, string $url = '/videos/capell-tour.mp4'): CapellMedia
{
    return CreateExternalVideoMediaAction::run($site, 'Capell tour', expectPresent(ExternalVideoUrl::parse($url)));
}

it('opens the media library as cards and remembers each person’s layout', function (): void {
    $site = Site::factory()->createOne();
    $media = CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads', 'name' => 'Campaign hero']);
    $first = test()->authenticatedUser();

    $component = Livewire::test(ListMedia::class)->assertCanSeeTableRecords([$media]);
    expect($component->instance()->tableLayout())->toBe(TableLayoutEnum::Grid)
        ->and($component->instance()->getTable()->getContentGrid())->not->toBeNull()
        ->and(collect($component->instance()->getTable()->getColumnsLayout())->first())->toBeInstanceOf(Stack::class);

    $component->callTableAction('switch-layout')
        ->assertTableColumnExists('usage_count');

    expect(resolve(AdminUserPreferenceStore::class)->get($first, 'media.table_layout'))->toBe('list');

    // A new page load for the same person keeps rows; someone else still gets cards.
    expect(Livewire::test(ListMedia::class)->instance()->tableLayout())->toBe(TableLayoutEnum::List);

    test()->actingAsAdmin();
    expect(Livewire::test(ListMedia::class)->instance()->tableLayout())->toBe(TableLayoutEnum::Grid);
});

it('offers one upload action with collapsed filters and no separate video or import action', function (): void {
    Site::factory()->createOne();

    $component = Livewire::test(ListMedia::class)
        ->assertActionExists('upload-files')
        ->assertActionDoesNotExist('add-youtube-video')
        ->assertTableFilterExists('size_band')
        ->assertTableFilterExists('mime_group');

    expect($component->instance()->getTable()->getFiltersLayout())->toBe(FiltersLayout::AboveContentCollapsible);
});

it('uploads several files at once and gives every item the batch title, alt text and credit', function (): void {
    $site = Site::factory()->createOne();
    $language = Language::factory()->english()->createOne();

    Livewire::test(ListMedia::class)
        ->callAction('upload-files', [
            'site_id' => $site->getKey(),
            'files' => [
                UploadedFile::fake()->image('hero-a.jpg'),
                UploadedFile::fake()->image('hero-b.jpg'),
                UploadedFile::fake()->create('brochure.pdf', 4, 'application/pdf'),
            ],
            'title' => 'Spring campaign',
            'alt' => 'People walking through a park in spring',
            'credit' => 'Photo: Capell studio',
        ])
        ->assertHasNoActionErrors();

    $uploads = CapellMedia::query()->where('collection_name', 'uploads')->orderBy('name')->get();
    expect($uploads)->toHaveCount(3);

    foreach ($uploads as $upload) {
        $translation = Translation::query()
            ->where('translatable_type', $upload->getMorphClass())
            ->where('translatable_id', $upload->getKey())
            ->where('language_id', $language->getKey())
            ->sole();

        expect($translation->title)->toBe('Spring campaign')
            ->and($translation->meta['credit'] ?? null)->toBe('Photo: Capell studio')
            ->and($translation->meta['alt'] ?? null)->toBe($upload->isImage() ? 'People walking through a park in spring' : null);
    }
});

it('creates a video file link from a pasted path with its own file type, name and readable labels', function (): void {
    $site = Site::factory()->createOne();

    Livewire::test(ListMedia::class)
        ->callAction('upload-files', [
            'site_id' => $site->getKey(),
            'video_url' => '/_capell/marketing/page-videos/capell-visual-overview/capell-visual-overview.mp4',
        ])
        ->assertHasNoActionErrors();

    $media = CapellMedia::query()->where('collection_name', MediaCollectionEnum::Video->value)->sole();

    expect($media->externalVideo()?->provider)->toBe('file')
        ->and($media->mime_type)->toBe('video/mp4')
        ->and($media->file_name)->toBe('capell-visual-overview.mp4')
        ->and($media->name)->toBe('Capell Visual Overview');

    Livewire::test(EditMedia::class, ['record' => $media->getRouteKey()])
        ->assertSee(__('capell-admin::media.external_video_heading'))
        ->assertSee(__('capell-admin::media.external_video_url'))
        ->assertSee(__('capell-admin::media.external_video_url_helper'))
        ->assertSchemaStateSet(['mime_type' => 'Video file link', 'file_name' => 'capell-visual-overview.mp4'])
        ->assertDontSee('video/youtube');
});

it('rejects a link that is not a video and a provider switch on an existing video', function (): void {
    $site = Site::factory()->createOne();

    Livewire::test(ListMedia::class)
        ->callAction('upload-files', ['site_id' => $site->getKey(), 'video_url' => 'https://example.com/page.html'])
        ->assertHasActionErrors(['video_url']);

    $video = workbenchFileVideo($site);

    Livewire::test(EditMedia::class, ['record' => $video->getRouteKey()])
        ->fillForm(['external_video_url' => 'https://youtu.be/FgalLC99jzY'])
        ->call('save')
        ->assertHasFormErrors(['external_video_url']);

    expect($video->refresh()->externalVideo()?->url)->toBe('/videos/capell-tour.mp4');
});

it('labels YouTube items as YouTube videos and shows their id instead of a fake file name', function (): void {
    $site = Site::factory()->createOne();
    $video = CreateExternalVideoMediaAction::run($site, 'Product tour', expectPresent(ExternalVideoUrl::parse('https://youtu.be/FgalLC99jzY')));

    Livewire::test(EditMedia::class, ['record' => $video->getRouteKey()])
        ->assertSchemaStateSet(['mime_type' => 'YouTube video', 'file_name' => 'FgalLC99jzY']);
});

it('shows a dash with a reason for linked videos of unknown size and the real size of a public file link', function (): void {
    $site = Site::factory()->createOne();
    $youtube = CreateExternalVideoMediaAction::run($site, 'Product tour', expectPresent(ExternalVideoUrl::parse('https://youtu.be/FgalLC99jzY')));
    $remote = workbenchFileVideo($site, 'https://videos.example.com/launch.webm');

    $directory = public_path('capell-test-videos');
    File::ensureDirectoryExists($directory);
    File::put($directory . '/tour.mp4', str_repeat('v', 2048));

    try {
        $local = workbenchFileVideo($site, '/capell-test-videos/tour.mp4');
        expect($local->size)->toBe(2048);

        config()->set('capell-admin.media_library.default_layout', 'list');

        Livewire::test(ListMedia::class)
            ->assertTableColumnFormattedStateSet('size', '—', $youtube)
            ->assertTableColumnFormattedStateSet('size', '—', $remote)
            ->assertTableColumnFormattedStateSet('size', '2 KB', $local)
            ->assertDontSee('0 B');

        $column = Livewire::test(ListMedia::class)->instance()->getTable()->getColumn('size');
        $column->record($remote);
        expect($column->getTooltip())->toBe(__('capell-admin::media.size_unknown_linked'));
    } finally {
        File::deleteDirectory($directory);
    }
});

it('names the record a media item is attached to and says plainly when it is unused', function (): void {
    Route::get('/admin/pages/{record}/edit', fn (): string => '')->name('filament.admin.resources.pages.edit');
    config()->set('capell-admin.media_library.default_layout', 'list');
    $page = Page::factory()->createOne(['name' => 'Showcase']);
    $attached = CapellMedia::factory()->model($page)->createOne(['collection_name' => 'images']);
    $orphan = CapellMedia::factory()->createOne(['collection_name' => 'images', 'model_type' => Page::class, 'model_id' => 999999]);

    Livewire::test(ListMedia::class)
        ->assertTableColumnStateSet('owner_label', 'Page: Showcase', $attached)
        ->assertTableColumnStateSet('owner_label', __('capell-admin::media.not_attached'), $orphan)
        ->assertTableColumnFormattedStateSet('usage_count', __('capell-admin::media.not_used'), $attached)
        ->assertSee(__('capell-admin::media.used_in'))
        ->assertDontSee('Page — Showcase');
});

it('keeps one visible edit action and moves the rest into the menu', function (): void {
    $site = Site::factory()->createOne();
    config()->set('capell-admin.media_library.default_layout', 'list');
    $file = $site->addMedia(UploadedFile::fake()->createWithContent('private.pdf', '%PDF private'))->toMediaCollection('uploads', 'local');
    $video = workbenchFileVideo($site, 'https://videos.example.com/launch.webm');

    Livewire::test(ListMedia::class)
        ->assertTableActionVisible('edit', $file)
        ->assertTableActionExists('edit', fn ($action): bool => $action->getLabel() === __('capell-admin::media.edit'), $file)
        ->assertTableActionVisible('replace-file', $file)
        ->assertTableActionHidden('replace-file', $video)
        ->assertTableActionDisabled('copy-public-link', $file)
        ->assertTableActionDoesNotExist('public-link-unavailable')
        ->assertTableActionVisible('delete', $file)
        ->assertDontSee(__('capell-admin::media.manage_media'));
});
