<?php

declare(strict_types=1);

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;

require_once dirname(__DIR__, 4) . '/tests/Support/DomQuery.php';

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('films', ['url' => 'https://films.example.test/library', 'visibility' => 'public']);
    config(['filesystems.disks.films' => ['driver' => 'local', 'url' => 'https://films.example.test/library', 'visibility' => 'public']]);

    resolve(FrontendState::class)
        ->withLanguage(Language::factory()->english()->createOne())
        ->withTheme(Theme::factory()->defaultMeta()->create());
});

function libraryUpload(string $name, string $mimeType, string $disk = 'public', string $contents = 'the bytes of the file'): Media
{
    $media = User::factory()->createOne()
        ->addMedia(UploadedFile::fake()->createWithContent($name, $contents))
        ->toMediaCollection('default', $disk);
    $media->forceFill(['mime_type' => $mimeType])->save();

    return Media::query()->whereKey($media->getKey())->firstOrFail();
}

function linkedFilm(string $address): Media
{
    $video = ExternalVideoUrl::parse($address);
    throw_unless($video instanceof ExternalVideoData, RuntimeException::class, 'Expected a film link the library accepts.');

    $media = Media::factory()->makeOne(['model_type' => 'library-film-test', 'model_id' => 1]);
    $media->setExternalVideo($video)->save();

    return $media;
}

function libraryPage(string $markup, Media $media, ?Media $picture = null): DOMXPath
{
    return domXPath(Blade::render('<main>' . $markup . '</main>', ['media' => $media, 'picture' => $picture]));
}

/** @return list<string> */
function printedAddresses(DOMXPath $page, string $query): array
{
    $addresses = [];

    foreach (domNodes($page, $query) as $attribute) {
        $addresses[] = (string) $attribute->nodeValue;
    }

    return $addresses;
}

/** What a visitor gets who opens the address: the file behind it, or null when nothing is there. */
function openedFile(string $address, string $disk): ?string
{
    $root = rtrim(url(Storage::disk($disk)->url('')), '/') . '/';

    return str_starts_with($address, $root)
        ? Storage::disk($disk)->get(rawurldecode(substr($address, strlen($root))))
        : null;
}

dataset('film places', [
    'on its own' => '<x-capell::media :media="$media" />',
    'as a video without a picture' => '<x-capell::media :media="$media" media_type="video" lightbox="true" />',
    'as a video with a picture' => '<x-capell::media :media="$media" media_type="video" :preview="$picture" />',
    'as an image source' => '<x-capell::image-source :image="$media" lightbox="true" />',
    'beside text' => '<x-capell::content :image="$media" title="Our tour" />',
    'the video component' => '<x-capell::media.video :media="$media" />',
    'the video component with a picture' => '<x-capell::media.video :media="$media" :image="$picture" />',
]);

it('plays a film from the library, with or without a preview picture', function (string $markup, string $disk): void {
    $film = libraryUpload('tour of the house.mp4', 'video/mp4', $disk, 'the film');
    $picture = libraryUpload('poster.jpg', 'image/jpeg', 'public', 'the poster');

    $page = libraryPage($markup, $film, $picture);
    $films = printedAddresses($page, '//video/@src | //video/source/@src | //video/@data-lightbox');

    expect($films)->not->toBeEmpty()
        ->and(array_map(static fn (string $address): ?string => openedFile($address, $disk), $films))->each->toBe('the film')
        ->and(array_map(static fn (string $address): ?string => openedFile($address, 'public'), printedAddresses($page, '//video/@poster')))->each->toBe('the poster')
        ->and(printedAddresses($page, '//img/@src'))->toBe([]);
})->with('film places')->with(['public', 'films']);

it('plays a film from the library, with or without a preview picture, when it is a link', function (string $markup, string $link): void {
    $page = libraryPage($markup, linkedFilm($link), libraryUpload('poster.jpg', 'image/jpeg'));

    expect(array_unique(printedAddresses($page, '//video/@src | //video/source/@src | //video/@data-lightbox')))->toBe([url($link)])
        ->and(printedAddresses($page, '//img/@src'))->toBe([]);
})->with('film places')->with([
    'on another server' => 'https://films.example.test/tour.mp4',
    'on this site' => '/videos/tour.mp4',
]);

it('plays a film from the library, with or without a preview picture, when it is on YouTube or Vimeo', function (string $markup, string $link, string $player): void {
    $page = libraryPage($markup, linkedFilm($link), libraryUpload('poster.jpg', 'image/jpeg'));
    $sources = printedAddresses($page, '//main//div[not(ancestor::template)]/a/@data-film-source');

    expect($sources)->toHaveCount(1)
        ->and($sources[0])->toStartWith($player);

    // Nothing is asked of the service before somebody presses play.
    foreach (printedAddresses($page, '//iframe/@src | //iframe/@srcdoc | //img/@src | //video//@src | //video/@poster | //video/@data-lightbox') as $address) {
        expect($address)->not->toMatch('/youtu|ytimg|vimeo/');
    }
})->with('film places')->with([
    'YouTube' => ['https://youtu.be/FgalLC99jzY', 'https://www.youtube-nocookie.com/embed/FgalLC99jzY'],
    'Vimeo' => ['https://vimeo.com/76979871', 'https://player.vimeo.com/video/76979871'],
]);

it('shows no player for a film the library cannot play', function (string $markup): void {
    $film = linkedFilm('https://films.example.test/tour.mp4');
    $film->setCustomProperty('capell.video.url', 'javascript:alert(1)')->save();

    $page = libraryPage($markup, $film, libraryUpload('poster.jpg', 'image/jpeg'));

    expect(printedAddresses($page, '//img/@src | //video/@src | //video/source/@src | //iframe/@srcdoc | //a/@data-film-source'))->toBe([]);
})->with('film places');

it('plays a sound from the library and links a document', function (): void {
    $sound = libraryPage('<x-capell::media :media="$media" />', libraryUpload('talk.mp3', 'audio/mpeg', 'films', 'the talk'));
    $document = libraryPage('<x-capell::media :media="$media" />', libraryUpload('prices.pdf', 'application/pdf', 'films', 'the prices'));

    expect(openedFile(printedAddresses($sound, '//audio/@src')[0], 'films'))->toBe('the talk')
        ->and(openedFile(printedAddresses($document, '//a/@href')[0], 'films'))->toBe('the prices')
        ->and(domText(domElement($document, '//a')))->not->toBe('')
        ->and(printedAddresses($sound, '//img/@src'))->toBe([])
        ->and(printedAddresses($document, '//img/@src'))->toBe([]);
});

it('shows a picture from the library', function (): void {
    $page = libraryPage('<x-capell::media :media="$media" />', libraryUpload('house.jpg', 'image/jpeg', 'films', 'the picture'));

    expect(openedFile(printedAddresses($page, '//img/@src')[0], 'films'))->toBe('the picture')
        ->and(domCount($page, '//video | //audio | //iframe'))->toBe(0);
});

it('shows a drawing as a picture, however its file begins', function (string $opening): void {
    $drawing = $opening . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><path d="M0 0"/></svg>';
    $media = User::factory()->createOne()
        ->addMedia(UploadedFile::fake()->createWithContent('logo.svg', $drawing))
        ->toMediaCollection('default', 'films');

    $page = libraryPage('<x-capell::media :media="$media" />', Media::query()->whereKey($media->getKey())->firstOrFail());

    expect(array_map(static fn (string $address): ?string => openedFile($address, 'films'), printedAddresses($page, '//img/@src')))->toBe([$drawing]);
})->with(['the drawing itself' => '', 'a comment' => "<!-- made by hand -->\n", 'a blank line' => "\n\n"]);
