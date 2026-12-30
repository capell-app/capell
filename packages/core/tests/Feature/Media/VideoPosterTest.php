<?php

declare(strict_types=1);

use Capell\Core\Actions\Media\FetchProvidedVideoDetailsAction;
use Capell\Core\Actions\Media\StoreVideoPosterAction;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('public');
});

function videoOnService(string $link = 'https://vimeo.com/76979871'): Media
{
    $site = Site::factory()->createOne();
    $media = Media::factory()->makeOne(['model_type' => $site->getMorphClass(), 'model_id' => $site->getKey()]);
    $media->setExternalVideo(expectPresent(ExternalVideoUrl::parse($link)))->save();

    return $media;
}

function pictureBytes(string $name = 'still.jpg', int $width = 640): string
{
    return UploadedFile::fake()->image($name, $width, 360)->getContent();
}

it('asks the service for the title and picture of a linked video', function (string $link, string $picture): void {
    $bytes = pictureBytes();
    Http::fake([
        'vimeo.com/api/oembed.json*' => Http::response(['title' => 'How we bake', 'thumbnail_url' => 'https://i.vimeocdn.com/video/1_1280.jpg']),
        'www.youtube.com/oembed*' => Http::response(['title' => 'How we bake', 'thumbnail_url' => 'https://i.ytimg.com/vi/FgalLC99jzY/hqdefault.jpg']),
        $picture => Http::response($bytes),
        '*' => Http::response('', 404),
    ]);

    $details = FetchProvidedVideoDetailsAction::run(expectPresent(ExternalVideoUrl::parse($link)));

    expect($details->title)->toBe('How we bake')->and($details->picture)->toBe($bytes);
})->with([
    'Vimeo' => ['https://vimeo.com/76979871', 'i.vimeocdn.com/*'],
    'YouTube, large picture' => ['https://youtu.be/FgalLC99jzY', 'i.ytimg.com/vi/FgalLC99jzY/maxresdefault.jpg'],
    'YouTube, only the small one' => ['https://youtu.be/FgalLC99jzY', 'i.ytimg.com/vi/FgalLC99jzY/hqdefault.jpg'],
]);

it('goes on without a picture when the service does not answer or names another server', function (mixed $answer): void {
    Http::fake(['vimeo.com/*' => $answer, '*' => Http::response(pictureBytes())]);

    expect(FetchProvidedVideoDetailsAction::run(expectPresent(ExternalVideoUrl::parse('https://vimeo.com/76979871')))->picture)->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => ! str_contains($request->url(), 'vimeo.com'));
})->with([
    'gone' => fn () => Http::response('', 404),
    'another server' => fn () => Http::response(['thumbnail_url' => 'http://169.254.169.254/latest/meta-data']),
    'not an answer' => fn () => Http::response('<html>'),
]);

it('asks nobody about a link to a file', function (): void {
    Http::fake();
    FetchProvidedVideoDetailsAction::run(expectPresent(ExternalVideoUrl::parse('https://films.example.test/tour.mp4')));

    Http::assertNothingSent();
});

it('shows the picture from this site, at an address without the number of the item', function (): void {
    $media = videoOnService();
    StoreVideoPosterAction::run($media, pictureBytes());
    $media->save();

    $poster = expectPresent($media->refresh()->videoPoster());
    Storage::disk('public')->assertExists($poster->path);
    expect($media->original_url)->toBe($poster->url())
        ->and($poster->url())->not->toContain('vimeo')
        ->and($poster->path)->not->toMatch('~/' . $media->getKey() . '/~');
});

it('refuses a file that is not a picture', function (string $bytes): void {
    expect(fn (): mixed => StoreVideoPosterAction::run(videoOnService(), $bytes))->toThrow(RuntimeException::class)
        ->and(Storage::disk('public')->allFiles('video-posters'))->toBe([]);
})->with(['page' => '<html><script>alert(1)</script></html>', 'drawing' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'nothing' => '']);

it('never reads a changed record as the place of another file', function (string $path): void {
    $media = videoOnService();
    $media->setCustomProperty('capell.poster', ['disk' => 'public', 'path' => $path]);

    expect($media->videoPoster())->toBeNull();
})->with(['../.env', 'video-posters/../../secret.jpg', '1/film.mp4']);

it('removes a picture once nothing shows it', function (): void {
    $media = videoOnService();
    StoreVideoPosterAction::run($media, pictureBytes());
    $media->save();
    $first = expectPresent($media->videoPoster())->path;

    StoreVideoPosterAction::run($media, pictureBytes('other.png', 320));
    $media->save();
    $second = expectPresent($media->videoPoster())->path;
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second);

    // A copy of the video, as a copied site makes, still needs the picture.
    $copy = videoOnService();
    $copy->setVideoPoster($media->videoPoster())->save();
    $media->delete();
    $media->forceDelete();
    Storage::disk('public')->assertExists($second);

    $copy->delete();
    Storage::disk('public')->assertExists($second);
    $copy->forceDelete();
    Storage::disk('public')->assertMissing($second);
});

it('asks once for the pictures of all videos that a purge removes', function (): void {
    $media = collect(range(1, 3))->map(static function (): Media {
        $video = videoOnService();
        StoreVideoPosterAction::run($video, pictureBytes());
        $video->save();

        return $video;
    });
    $paths = $media->map(static fn (Media $video): string => expectPresent($video->videoPoster())->path);

    // A copy that stays still needs the first picture.
    videoOnService()->setVideoPoster(expectPresent($media->first())->videoPoster())->save();
    $media->each(static fn (Media $video) => $video->delete());
    Media::onlyTrashed()->toBase()->update(['deleted_at' => now()->subDays(40)]);

    $questions = 0;
    DB::listen(static function (QueryExecuted $query) use (&$questions): void {
        $questions += (int) (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'poster'));
    });

    expect(Artisan::call('capell:purge-soft-deleted-media'))->toBe(0)
        ->and($questions)->toBe(1)->and(Media::onlyTrashed()->count())->toBe(0);
    Storage::disk('public')->assertExists($paths[0]);
    Storage::disk('public')->assertMissing([$paths[1], $paths[2]]);
});

it('leaves no picture without a row when a purge is stopped halfway, and keeps the row of a picture that cannot be removed', function (): void {
    $media = collect(range(1, 3))->map(static function (): Media {
        $video = videoOnService();
        StoreVideoPosterAction::run($video, pictureBytes());
        $video->save();
        $video->delete();

        return $video;
    });
    $paths = $media->map(static fn (Media $video): string => expectPresent($video->videoPoster())->path);
    Media::onlyTrashed()->toBase()->update(['deleted_at' => now()->subDays(40)]);

    // Storage cannot remove a file where a folder with something in it stands.
    Storage::disk('public')->delete($paths[1]);
    Storage::disk('public')->put($paths[1] . '/held', 'x');

    // The process can end after any row, so at that moment nothing may be left that only the row named.
    $lost = [];
    Media::forceDeleted(static function (Media $gone) use (&$lost): void {
        $path = expectPresent($gone->videoPoster())->path;

        if (Storage::disk('public')->exists($path)) {
            $lost[] = $path;
        }
    });

    expect(Artisan::call('capell:purge-soft-deleted-media'))->toBe(0)
        ->and($lost)->toBe([])
        ->and(Artisan::output())->toContain('1 media row(s) stay')->toContain('Purged 2 media row(s).')
        ->and(Media::onlyTrashed()->pluck('id')->all())->toBe([expectPresent($media[1])->getKey()]);
    Storage::disk('public')->assertMissing([$paths[0], $paths[2]]);

    // Once storage lets go of it, the next purge takes the rest.
    Storage::disk('public')->deleteDirectory($paths[1]);
    Artisan::call('capell:purge-soft-deleted-media');
    expect(Media::onlyTrashed()->count())->toBe(0);
});
