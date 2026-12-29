<?php

declare(strict_types=1);

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Data\Media\StandardVideoData;
use Capell\Core\Data\Media\VideoPosterData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Media\CaptionsFile;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Frontend\Actions\BuildVideoPlaceAction;
use Capell\Frontend\Data\VideoPlaceData;
use Capell\Frontend\Support\Media\VideoPlayerAssets;
use Capell\Frontend\Support\State\FrontendState;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require_once dirname(__DIR__, 4) . '/tests/Support/DomQuery.php';

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('public', ['url' => 'https://bakery.example.test/storage']);
    $this->english = Language::factory()->english()->createOne();
    $this->german = Language::factory()->createOne(['code' => 'de', 'name' => 'German']);
    $this->site = Site::factory()->createOne(['language_id' => $this->english->id]);

    resolve(FrontendState::class)
        ->withLanguage($this->english)
        ->withTheme(Theme::factory()->defaultMeta()->create());
});

/** @param array<string, array<string, mixed>> $words the words by language code */
function placedVideo(Site $site, string $link, string $title, array $words = [], bool $withPoster = true, ?int $id = null): Media
{
    $video = ExternalVideoUrl::parse($link);
    throw_unless($video instanceof ExternalVideoData, RuntimeException::class, 'Expected a link the library accepts.');

    $media = Media::factory()->makeOne(['model_type' => $site->getMorphClass(), 'model_id' => $site->getKey(), 'name' => $title]);
    $media->setExternalVideo($video);

    if ($id !== null) {
        $media->forceFill(['id' => $id]);
    }

    if ($withPoster) {
        $media->setVideoPoster(new VideoPosterData('public', VideoPosterData::Directory . '/' . $media->uuid . '/' . substr(md5($title), 0, 16) . '.jpg'));
    }

    $media->save();

    foreach ($words as $code => $meta) {
        $media->translations()->create(['language_id' => Language::query()->where('code', $code)->sole()->getKey(), 'title' => $meta['title'] ?? $title, 'meta' => $meta]);
    }

    return $media->refresh();
}

/** @return array<string, mixed> */
function captionsSaying(string $line): array
{
    return CaptionsFile::read('film.vtt', "WEBVTT\n\n00:01.000 --> 00:03.000\n{$line}\n")->toArray();
}

function standardVideoIs(Site $site, ?Media $media, array $languages = []): void
{
    $site->meta = [...($site->meta ?? []), StandardVideoData::META_KEY => ['media_id' => $media?->getKey(), 'languages' => $languages]];
    $site->save();
}

function renderedPlace(VideoPlaceData $place): string
{
    return Blade::render('<main><x-capell::media.film :film="$place" /></main>', ['place' => $place]);
}

/** What somebody sees before anything is pressed: the page without the parts kept for later. */
function visibleWords(string $html): string
{
    $seen = preg_replace('#<template data-film-part.*?</template>\s*(?=<template data-film-part|<script|</div>)#s', '', $html);

    return trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<details.*?</details>#s', '', (string) $seen))));
}

it('shows a video with its own picture and title, and opens the film without a script', function (): void {
    $video = placedVideo($this->site, 'https://films.example.test/sourdough.mp4', 'Sourdough');
    $html = renderedPlace(BuildVideoPlaceAction::run($video, $this->site));
    $page = domXPath($html);

    expect(visibleWords($html))->toContain('Sourdough')
        ->and(domElement($page, '//a[@data-film-play]')->getAttribute('href'))->toBe('https://films.example.test/sourdough.mp4')
        ->and(domElement($page, '//a[@data-film-play]/img')->getAttribute('src'))->toContain('/video-posters/');
});

it('names neither a record nor a place on the server', function (): void {
    $video = placedVideo($this->site, 'https://films.example.test/sourdough.mp4', 'Sourdough', ['en' => ['captions' => captionsSaying('Hello')]], id: 987654);
    $html = renderedPlace(BuildVideoPlaceAction::run($video, $this->site));

    expect($html)->toContain('/_capell/captions/')
        ->not->toContain('987654')
        ->not->toContain(storage_path())
        ->not->toContain(base_path());
});

it('asks nothing of YouTube or Vimeo in the page itself', function (string $link, string $service): void {
    $video = placedVideo($this->site, $link, 'Fresh bread');
    $page = domXPath(renderedPlace(BuildVideoPlaceAction::run($video, $this->site)));

    // Everything a browser would load by itself.
    $loaded = domNodes($page, '//iframe/@src | //iframe/@srcdoc | //img/@src | //video/@src | //video/@poster | //source/@src | //script/@src | //link/@href');

    foreach ($loaded as $address) {
        expect((string) $address->nodeValue)->not->toMatch('/youtu|ytimg|vimeo/');
    }

    expect(domElement($page, '//a[@data-film-play]')->getAttribute('href'))->toStartWith('https://')
        ->and(domText(domElement($page, '//a[@data-film-play]')))->toContain($service);
})->with([
    'YouTube' => ['https://youtu.be/FgalLC99jzY', 'YouTube'],
    'Vimeo' => ['https://vimeo.com/76979871', 'Vimeo'],
    "a film file on Vimeo's own servers" => ['https://player.vimeo.com/external/76979871.hd.mp4?s=0a1b2c3d', 'Vimeo'],
]);

it("asks nothing of Vimeo in the older media components for a film file on Vimeo's own servers", function (string $markup): void {
    $video = placedVideo($this->site, 'https://player.vimeo.com/external/76979871.hd.mp4?s=0a1b2c3d', 'Fresh bread', withPoster: false);
    $page = domXPath('<main>' . Blade::render($markup, ['media' => $video]) . '</main>');

    foreach (domNodes($page, '//iframe/@src | //img/@src | //video/@src | //source/@src') as $address) {
        expect((string) $address->nodeValue)->not->toContain('vimeo');
    }

    expect(domCount($page, '//a[@data-film-play]'))->toBe(1);
})->with(['<x-capell::media :media="$media" />', '<x-capell::media.video :media="$media" />']);

it("does not let a film file on Vimeo's own servers stand in for another", function (): void {
    standardVideoIs($this->site, placedVideo($this->site, 'https://player.vimeo.com/external/76979871.hd.mp4?s=0a1b2c3d', 'Fresh bread'));

    expect(BuildVideoPlaceAction::run(null, $this->site->refresh())->isEmpty())->toBeTrue();
});

it('shows the standard video where none was chosen or the chosen one was deleted', function (bool $wasChosen): void {
    standardVideoIs($this->site, placedVideo($this->site, 'https://films.example.test/morning.mp4', 'A morning in the shop'));
    $video = $wasChosen ? placedVideo($this->site, 'https://films.example.test/secret.mp4', 'Withdrawn film') : null;
    $video?->delete();

    $html = renderedPlace(BuildVideoPlaceAction::run($video, $this->site->refresh()));

    expect(visibleWords($html))->toContain('A morning in the shop')
        ->and($html)->not->toContain('Withdrawn film')
        ->not->toContain('secret.mp4');
})->with(['none chosen' => false, 'deleted' => true]);

it("shows the place's own title and link without any video", function (): void {
    $video = placedVideo($this->site, 'https://films.example.test/secret.mp4', 'Withdrawn film');
    $video->delete();

    $html = renderedPlace(BuildVideoPlaceAction::run($video, $this->site, title: 'Our bread', linkUrl: '/videos'));

    expect(visibleWords($html))->toContain('Our bread')
        ->and(domElement(domXPath($html), '//a')->getAttribute('href'))->toBe('/videos')
        ->and($html)->not->toContain('Withdrawn film');
});

it('prints nothing with no video, no picture and nothing to link to', function (): void {
    $html = renderedPlace(BuildVideoPlaceAction::run(null, $this->site, title: 'Our bread'));

    expect(trim(strip_tags($html)))->toBe('')
        ->and(domCount(domXPath($html), '//main/*'))->toBe(0);
});

it("uses the standard video of the page's language first", function (): void {
    $everywhere = placedVideo($this->site, 'https://films.example.test/morning.mp4', 'A morning in the shop');
    $german = placedVideo($this->site, 'https://films.example.test/willkommen.mp4', 'Willkommen');
    standardVideoIs($this->site, $everywhere, [['language_id' => $this->german->id, 'media_id' => $german->id]]);
    $site = $this->site->refresh();

    expect(BuildVideoPlaceAction::run(null, $site, $this->german)->standard?->title)->toBe('Willkommen')
        ->and(BuildVideoPlaceAction::run(null, $site, $this->english)->standard?->title)->toBe('A morning in the shop');

    $german->delete();
    expect(BuildVideoPlaceAction::run(null, $site, $this->german)->standard?->title)->toBe('A morning in the shop');

    $everywhere->delete();
    expect(BuildVideoPlaceAction::run(null, $site, $this->german)->isEmpty())->toBeTrue();
});

it('carries what is said, and says so when it is in another language', function (): void {
    $video = placedVideo($this->site, 'https://films.example.test/brot.mp4', 'Brot', ['de' => ['transcript' => "Guten Tag.\n<b>Brot</b>"]]);
    $english = domXPath(renderedPlace(BuildVideoPlaceAction::run($video, $this->site, $this->english)));
    $german = domXPath(renderedPlace(BuildVideoPlaceAction::run($video, $this->site, $this->german)));

    expect(domText(domElement($english, '//details')))->toContain('Guten Tag.')->toContain('<b>Brot</b>')
        ->and(domCount($english, '//details//*[@lang="de"]'))->toBe(1)
        ->and(domCount($german, '//details//*[@lang]'))->toBe(0);
});

it("sends the captions of each language, the page's own first", function (): void {
    $video = placedVideo($this->site, 'https://films.example.test/brot.mp4', 'Bread', [
        'de' => ['captions' => captionsSaying('Guten Tag')],
        'en' => ['captions' => captionsSaying('Good morning')],
    ]);
    $tracks = BuildVideoPlaceAction::run($video, $this->site, $this->english)->video->tracks;

    expect(array_column($tracks, 'language'))->toBe(['en', 'de'])
        ->and($tracks[0]->default)->toBeTrue()
        ->and($tracks[1]->default)->toBeFalse();

    $response = $this->get($tracks[1]->url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->getContent())->toStartWith('WEBVTT')->toContain('Guten Tag')
        ->and($response->headers->get('Content-Type'))->toStartWith('text/vtt')
        ->and($response->headers->get('Cache-Control'))->toContain('immutable')
        ->and($response->headers->getCookies())->toBe([]);
});

it('keeps an old address of captions out of caches and forgets the captions of a deleted video', function (): void {
    $video = placedVideo($this->site, 'https://films.example.test/brot.mp4', 'Bread', ['en' => ['captions' => captionsSaying('Good morning')]]);
    $address = '/_capell/captions/' . $video->uuid . '/en';

    expect($this->get($address . '?v=old')->assertOk()->headers->get('Cache-Control'))->toContain('no-store');
    $this->get('/_capell/captions/' . $video->uuid . '/de')->assertNotFound();

    $video->delete();
    $this->get($address)->assertNotFound();
});

it("serves the player's files from this site, kept by their content", function (string $asset, string $type): void {
    $assets = resolve(VideoPlayerAssets::class);
    $response = $this->get($assets->url($asset))->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith($type)
        ->and($response->headers->get('Cache-Control'))->toContain('immutable')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->getContent())->toBe($assets->contents($asset));

    $old = $this->get('/_capell/video-player/' . $asset . '?v=old')->assertFound();
    expect($old->headers->get('Location'))->toEndWith($assets->url($asset));
})->with([[VideoPlayerAssets::Script, 'text/javascript'], [VideoPlayerAssets::Style, 'text/css']]);

/**
 * The places the browser test opens, from the views a site uses. Write its page again with
 * CAPELL_WRITE_VIDEO_FIXTURE=1 after changing the hooks the player's script works with.
 *
 * @return array<string, VideoPlaceData>
 */
function placesForTheBrowser(Site $site): array
{
    $words = ['en' => ['transcript' => 'Good morning. Today we bake a sourdough.', 'captions' => captionsSaying('Good morning')]];
    $film = placedVideo($site, 'https://films.example.test/sourdough.webm', 'How we bake a sourdough', $words);
    $still = placedVideo($site, 'https://films.example.test/still.webm', 'Without a picture', withPoster: false);
    $youTube = placedVideo($site, 'https://youtu.be/FgalLC99jzY', 'How to keep bread fresh for four days', ['en' => ['transcript' => 'Keep it in paper.']]);
    $vimeo = placedVideo($site, 'https://vimeo.com/76979871', 'A film on Vimeo');
    $vimeoFile = placedVideo($site, 'https://player.vimeo.com/external/76979871.hd.webm?s=0a1b2c3d', 'A film file on Vimeo', withPoster: false);
    $morning = placedVideo($site, 'https://films.example.test/morning.webm', 'A morning in the shop', ['en' => ['captions' => captionsSaying('Come in')]]);
    $withoutStandard = [
        'nothing' => BuildVideoPlaceAction::run(null, $site, title: 'Our bread', linkUrl: '/videos'),
        'file' => BuildVideoPlaceAction::run($film, $site),
        'still' => BuildVideoPlaceAction::run($still, $site),
        'youtube' => BuildVideoPlaceAction::run($youTube, $site),
        'vimeo' => BuildVideoPlaceAction::run($vimeo, $site),
        'vimeo-file' => BuildVideoPlaceAction::run($vimeoFile, $site),
        'youtube-in-place' => BuildVideoPlaceAction::run($youTube, $site, opensWindow: false),
        'file-in-place' => BuildVideoPlaceAction::run($film, $site, opensWindow: false),
    ];
    standardVideoIs($site, $morning);
    $site->refresh();

    return [
        ...$withoutStandard,
        'nothing-standard' => BuildVideoPlaceAction::run(null, $site, title: 'Our bread', linkUrl: '/videos'),
        'file-standard' => BuildVideoPlaceAction::run($film, $site),
        'youtube-standard' => BuildVideoPlaceAction::run($youTube, $site),
    ];
}

/** @return array<string, list<string>> the hooks each place gives the script */
function hooksOf(string $html): array
{
    $hooks = [];

    foreach (preg_split('/(?=<section id=")/', $html) ?: [] as $section) {
        if (preg_match('/^<section id="([a-z-]+)">/', $section, $name) !== 1) {
            continue;
        }

        preg_match_all('/data-film[a-z-]*(?:="(?:window|place|file|youtube|vimeo|video|standard|picture|ask|refused|unreachable|[a-z]+-note)")?/', $section, $found);
        $hooks[$name[1]] = array_values(array_unique($found[0]));
        sort($hooks[$name[1]]);
    }

    return $hooks;
}

it('gives the browser test the same places a site prints', function (): void {
    $html = '';

    foreach (placesForTheBrowser($this->site) as $name => $place) {
        $html .= '<section id="' . $name . '">' . "\n" . Blade::render('<x-capell::media.film :film="$place" />', ['place' => $place]) . "\n</section>\n";
    }

    $file = dirname(__DIR__) . '/Browser/fixtures/video-places.html';

    if (getenv('CAPELL_WRITE_VIDEO_FIXTURE') === '1') {
        file_put_contents($file, preg_replace('/[ \t]+$/m', '', $html));
    }

    expect(hooksOf((string) file_get_contents($file)))->toBe(hooksOf($html));
});
