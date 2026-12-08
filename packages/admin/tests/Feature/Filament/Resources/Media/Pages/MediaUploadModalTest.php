<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\CreateExternalVideoMediaAction;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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

it('offers one upload action and no separate video or import action', function (): void {
    Site::factory()->createOne();

    Livewire::test(ListMedia::class)
        ->assertActionExists('upload-files')
        ->assertActionDoesNotExist('add-youtube-video')
        ->assertDontSee(__('capell-admin::exchanger.import.action_label'));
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

it('creates a video from a link pasted into the upload modal and refuses a link that is not a video', function (): void {
    $site = Site::factory()->createOne();

    Livewire::test(ListMedia::class)
        ->callAction('upload-files', ['site_id' => $site->getKey(), 'video_url' => 'https://example.com/page.html'])
        ->assertHasActionErrors(['video_url']);

    expect(CapellMedia::query()->count())->toBe(0);

    Livewire::test(ListMedia::class)
        ->callAction('upload-files', [
            'site_id' => $site->getKey(),
            'video_url' => '/videos/capell-tour.mp4',
            'title' => 'Capell tour',
            'credit' => 'Capell studio',
        ])
        ->assertHasNoActionErrors();

    $video = CapellMedia::query()->where('collection_name', MediaCollectionEnum::Video->value)->sole();
    expect($video->name)->toBe('Capell tour')
        ->and($video->externalVideo()?->provider)->toBe('file')
        ->and(Translation::query()->where('translatable_id', $video->getKey())->where('translatable_type', $video->getMorphClass())->sole()->meta['credit'] ?? null)->toBe('Capell studio');
});
