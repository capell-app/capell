<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\CreateExternalVideoMediaAction;
use Capell\Admin\Actions\Media\UpdateMediaAction;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('media');

beforeEach(function (): void {
    test()->actingAsAdmin();
    DB::commit();
    Storage::fake('local');
    Storage::fake('public');
    config()->set('capell.media.model', Media::class);
    config()->set('media-library.media_model', Media::class);
    Http::fake([
        'vimeo.com/api/oembed.json*' => Http::response(['title' => 'How we bake a sourdough', 'thumbnail_url' => 'https://i.vimeocdn.com/video/1_1280.jpg']),
        'i.vimeocdn.com/*' => Http::response(UploadedFile::fake()->image('still.jpg', 1280, 720)->getContent()),
        '*' => Http::response('', 404),
    ]);
});

const SPOKEN_CAPTIONS = "WEBVTT\n\n00:01.000 --> 00:03.000\nWe start the dough at four.\n\n00:03.000 --> 00:05.000\nIt rests all day.\n";

function filmInLibrary(string $link = 'https://films.example.test/tour.mp4'): Media
{
    return CreateExternalVideoMediaAction::run(Site::factory()->createOne(), 'Our tour', expectPresent(ExternalVideoUrl::parse($link)));
}

function captionsFile(string $contents = SPOKEN_CAPTIONS, string $name = 'how-we-bake.vtt'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents);
}

it('adds a Vimeo video with its title and picture kept on this site', function (): void {
    $site = Site::factory()->createOne();

    Livewire::test(ListMedia::class)
        ->callAction('upload-files', ['site_id' => $site->getKey(), 'video_url' => 'https://vimeo.com/76979871'])
        ->assertHasNoActionErrors();

    $video = Media::query()->sole();
    Storage::disk('public')->assertExists(expectPresent($video->videoPoster())->path);
    expect($video->name)->toBe('How we bake a sourdough')
        ->and($video->getUrl())->toBe('https://vimeo.com/76979871');

    Livewire::test(EditMedia::class, ['record' => $video->getRouteKey()])
        ->assertSee($video->videoPoster()?->url())
        ->assertSee('https://vimeo.com/76979871');
});

it('says before the upload that the direct address of a video is open to everyone', function (): void {
    Site::factory()->createOne();

    Livewire::test(ListMedia::class)
        ->mountAction('upload-files')
        ->assertMountedActionModalSee(__('capell-admin::media.upload_video_address'));
});

it('saves what a video shows and says in each language', function (): void {
    $english = Language::factory()->english()->createOne();
    $german = Language::factory()->german()->createOne();
    $video = filmInLibrary();

    Livewire::test(EditMedia::class, ['record' => $video->getRouteKey()])
        ->fillForm([
            'name' => 'How we bake a sourdough',
            'filmed_on' => '2026-11-03',
            'poster_upload' => UploadedFile::fake()->image('dough.jpg', 1280, 720),
            'primary.meta.description' => 'Agnes bakes one batch.',
            'primary.meta.captions_upload' => captionsFile(),
            'primary.meta.transcript' => 'We start the dough at four.',
            'primary.meta.chapters' => "0:00 Feeding the starter\n0:38 Folding",
            'words.' . $german->id . '.title' => 'So backen wir',
            'words.' . $german->id . '.meta.transcript' => 'Wir beginnen um vier.',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $video = $video->fresh();
    $words = expectPresent($video?->videoWords($english));
    $inGerman = expectPresent($video?->videoWords($german));
    expect($video?->name)->toBe('How we bake a sourdough')
        ->and($video?->filmedOn()?->format('Y-m-d'))->toBe('2026-11-03')
        ->and($words->title)->toBe('How we bake a sourdough')
        ->and($words->description)->toBe('Agnes bakes one batch.')
        ->and($words->transcript)->toBe('We start the dough at four.')
        ->and($words->chapters)->toContain('0:38 Folding')
        ->and($words->captions?->name)->toBe('how-we-bake.vtt')
        ->and($words->captions?->lines)->toBe(2)
        ->and($inGerman->title)->toBe('So backen wir')
        ->and($inGerman->transcript)->toBe('Wir beginnen um vier.')
        ->and($inGerman->captions)->toBeNull();
    Storage::disk('public')->assertExists(expectPresent($video?->videoPoster())->path);

    // Opening and saving again changes nothing, and removing the captions leaves the other words.
    Livewire::test(EditMedia::class, ['record' => $video?->getRouteKey()])
        ->assertSee('how-we-bake.vtt')
        ->call('save')
        ->assertHasNoFormErrors();
    expect($video?->fresh()?->videoWords($english))->toEqual($words)
        ->and($video?->fresh()?->videoWords($german))->toEqual($inGerman);

    Livewire::test(EditMedia::class, ['record' => $video?->getRouteKey()])
        ->fillForm(['primary.meta.captions_remove' => true])
        ->call('save')
        ->assertHasNoFormErrors();
    expect($video?->fresh()?->videoWords($english)?->captions)->toBeNull()
        ->and($video?->fresh()?->videoWords($english)?->transcript)->toBe($words->transcript);
});

it('refuses a captions file with code in it and keeps the captions there are', function (string $contents, string $name): void {
    $english = Language::factory()->english()->createOne();
    $video = filmInLibrary();
    UpdateMediaAction::run($video, ['name' => 'Our tour', 'external_video_url' => 'https://films.example.test/tour.mp4', 'translations' => [
        ['language_id' => $english->id, 'title' => 'Our tour', 'meta' => ['captions_upload' => captionsFile()]],
    ]]);

    Livewire::test(EditMedia::class, ['record' => $video->getRouteKey()])
        ->fillForm(['primary.meta.captions_upload' => captionsFile($contents, $name)])
        ->call('save')
        ->assertHasFormErrors(['primary.meta.captions_upload']);

    expect($video->fresh()?->videoWords($english)?->captions?->name)->toBe('how-we-bake.vtt');
})->with([
    'script' => ["WEBVTT\n\n00:01.000 --> 00:03.000\n<script>alert(1)</script>\n", 'new.vtt'],
    'page' => ['<!doctype html><script>alert(1)</script>', 'new.vtt'],
    'another kind of file' => [SPOKEN_CAPTIONS, 'new.html'],
]);

it('refuses captions with code in them whichever tool sends them', function (): void {
    $english = Language::factory()->english()->createOne();
    $video = filmInLibrary();

    expect(fn (): mixed => UpdateMediaAction::run($video, ['name' => 'Our tour', 'external_video_url' => 'https://films.example.test/tour.mp4', 'translations' => [
        ['language_id' => $english->id, 'meta' => ['captions_upload' => captionsFile("WEBVTT\n\n00:01.000 --> 00:03.000\n<img src=x onerror=alert(1)>\n")]],
    ]]))->toThrow(ValidationException::class);

    // Captions sent as ready text are no file somebody checked, so they are not taken.
    UpdateMediaAction::run($video, ['name' => 'Our tour', 'external_video_url' => 'https://films.example.test/tour.mp4', 'translations' => [
        ['language_id' => $english->id, 'meta' => ['captions' => ['name' => 'x.vtt', 'vtt' => "WEBVTT\n\n<script>alert(1)</script>", 'lines' => 1]]],
    ]]);
    expect($video->fresh()?->videoWords($english)?->captions)->toBeNull();
});

it('fills in what is said from the captions', function (): void {
    $english = Language::factory()->english()->createOne();
    $video = filmInLibrary();

    Livewire::test(EditMedia::class, ['record' => $video->getRouteKey()])
        ->fillForm(['primary.meta.captions_upload' => captionsFile()])
        ->callAction(TestAction::make('fillTranscript')->schemaComponent('primary.meta.transcript'))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($video->fresh()?->videoWords($english)?->transcript)->toBe('We start the dough at four. It rests all day.');
});

it('names the line of the chapters that has no time', function (): void {
    Language::factory()->english()->createOne();

    Livewire::test(EditMedia::class, ['record' => filmInLibrary()->getRouteKey()])
        ->fillForm(['primary.meta.chapters' => "0:00 Welcome\nFolding"])
        ->call('save')
        ->assertHasFormErrors(['primary.meta.chapters']);
});

it('refuses a picture that is not one', function (): void {
    Language::factory()->english()->createOne();

    Livewire::test(EditMedia::class, ['record' => filmInLibrary()->getRouteKey()])
        ->fillForm(['poster_upload' => UploadedFile::fake()->createWithContent('dough.jpg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>')])
        ->call('save')
        ->assertHasFormErrors(['poster_upload']);
});
