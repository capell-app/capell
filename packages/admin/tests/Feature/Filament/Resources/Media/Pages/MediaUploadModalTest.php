<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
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

it('offers one upload action and no separate video or import action', function (): void {
    Site::factory()->createOne();

    Livewire::test(ListMedia::class)
        ->assertActionExists('upload-files')
        ->assertActionDoesNotExist('add-youtube-video')
        ->assertDontSee(__('capell-admin::exchanger.import.action_label'));
});

it('uploads several files at once and gives every item the batch title, alt text and credit', function (): void {
    // The site's own language must be the English one: a second, factory-made default language would
    // win the batch's language choice whenever it drew order 1 and a name sorting before "English".
    $language = Language::factory()->english()->createOne();
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);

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

it('uploads to the site picked in the header without asking for one', function (): void {
    $chosen = Site::factory()->createOne();
    Site::factory()->createOne();
    session()->put('capell.current_site_id', $chosen->getKey());

    Livewire::test(ListMedia::class)
        ->callAction('upload-files', ['files' => [UploadedFile::fake()->image('beach.jpg')]])
        ->assertHasNoActionErrors();

    expect(CapellMedia::query()->sole()->model_id)->toBe($chosen->getKey());
});

it('asks which site to upload to while viewing all sites', function (): void {
    Site::factory()->count(2)->create();

    Livewire::test(ListMedia::class)
        ->callAction('upload-files', ['files' => [UploadedFile::fake()->image('beach.jpg')]])
        ->assertHasActionErrors(['site_id']);

    expect(CapellMedia::query()->count())->toBe(0);
});

it('uploads dropped files to the current site at once', function (): void {
    $site = Site::factory()->createOne();
    Site::factory()->createOne();
    session()->put('capell.current_site_id', $site->getKey());

    Livewire::test(ListMedia::class)
        ->assertSeeHtml('data-media-drop-upload')
        ->set('droppedFiles', [UploadedFile::fake()->image('dropped-a.jpg'), UploadedFile::fake()->image('dropped-b.jpg')])
        ->call('uploadDroppedFiles')
        ->assertHasNoErrors()
        ->assertNotified()
        ->assertSet('droppedFiles', []);

    $uploads = CapellMedia::query()->orderBy('file_name')->get();
    expect($uploads)->toHaveCount(2)
        ->and($uploads->pluck('model_id')->unique()->all())->toBe([$site->getKey()]);
});

it('says how large a file can be, and why one was refused, before anything is stored', function (UploadedFile $file, string $message): void {
    config()->set('media-library.max_file_size', 1024 * 1024);
    $site = Site::factory()->createOne();
    session()->put('capell.current_site_id', $site->getKey());

    $component = Livewire::test(ListMedia::class)
        ->mountAction('upload-files')
        ->assertMountedActionModalSee('Each file can be up to 1 MB.')
        ->setActionData(['files' => [$file]])
        ->callMountedAction()
        ->assertHasActionErrors(['files']);

    expect($component->errors()->all())->toBe([$message]);

    Livewire::test(ListMedia::class)
        ->set('droppedFiles', [$file])
        ->call('uploadDroppedFiles')
        ->assertNotified(__('capell-admin::media.upload_drop_failed'));

    expect(CapellMedia::query()->count())->toBe(0);
})->with([
    'a file over the limit' => fn (): array => [UploadedFile::fake()->create('film.pdf', 1500, 'application/pdf'), '"film.pdf" was not uploaded: it is over 1 MB. Make it smaller and upload it again.'],
    'text called .jpg' => fn (): array => [UploadedFile::fake()->createWithContent('notes.jpg', 'only words'), '"notes.jpg" was not uploaded: it is damaged or is not a photo. Open it on your computer, save it again as a JPG or PNG and upload that.'],
    'an empty photo' => fn (): array => [UploadedFile::fake()->createWithContent('empty.png', ''), '"empty.png" was not uploaded: it is damaged or is not a photo. Open it on your computer, save it again as a JPG or PNG and upload that.'],
]);

it('says so when dropped files never arrived', function (): void {
    Site::factory()->createOne();

    Livewire::test(ListMedia::class)
        ->call('reportFailedDrop')
        ->assertNotified(__('capell-admin::media.upload_drop_failed'));
});

it('offers no drop upload while viewing all sites', function (): void {
    Site::factory()->count(2)->create();

    Livewire::test(ListMedia::class)
        ->assertDontSeeHtml('data-media-drop-upload')
        ->set('droppedFiles', [UploadedFile::fake()->image('dropped.jpg')])
        ->call('uploadDroppedFiles')
        ->assertForbidden();

    expect(CapellMedia::query()->count())->toBe(0);
});
