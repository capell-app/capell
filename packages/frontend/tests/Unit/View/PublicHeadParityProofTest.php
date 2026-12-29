<?php

declare(strict_types=1);

use Capell\Core\Contracts\PublicRenderData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\AiDisclosure;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Enums\SiteAiDisclosure;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\ThemeStudio\Contracts\ThemeRuntimeSettings;
use Capell\Frontend\Data\Assets\RenderedFrontendResourcesData;
use Capell\Frontend\Data\FrontendMediaHintData;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Enums\RenderHookScenario;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Tests\Fixtures\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\View;

require_once dirname(__DIR__, 5) . '/tests/Support/FrontendViewFixture.php';

it('gives each visitor the page, site and theme head without queries or model payloads', function (bool $signedIn, bool $populated, bool $sections): void {
    if ($signedIn) {
        $visitor = new User(['name' => 'Private head visitor']);
        $this->actingAs($visitor);
        $this->assertAuthenticatedAs($visitor);
    } else {
        $this->assertGuest();
    }

    $page = frontendViewFixture()['page'];
    $state = resolve(FrontendState::class);
    $site = $state->site() ?? throw new RuntimeException('Expected a site in the public head fixture.');
    $language = new Language(['code' => 'en', 'locale' => 'en_GB']);
    $language->id = 1;

    $french = new Language(['code' => 'fr', 'locale' => 'fr_FR']);
    $french->id = 2;

    $domain = new SiteDomain(['domain' => 'example.test', 'scheme' => 'https', 'path' => '']);
    $englishUrl = new PageUrl(['url' => '/news', 'language_id' => 1, 'status' => true]);
    $englishUrl->setRelation('language', $language)->setRelation('siteDomain', $domain);
    $frenchUrl = new PageUrl(['url' => '/actualites', 'language_id' => 2, 'status' => true]);
    $frenchUrl->setRelation('language', $french)->setRelation('siteDomain', $domain);
    $page->setRelation('pageUrl', $englishUrl);
    $page->setRelation('pageUrls', new EloquentCollection($populated ? [$frenchUrl, $englishUrl] : [$englishUrl]));

    $translation = new Translation(['language_id' => 1, 'title' => 'News & events', 'meta' => $populated ? [
        'title' => 'Latest :site', 'description' => '<b>Public</b> description', 'keywords' => 'arts, events',
    ] : []]);
    $page->setRelation('translation', $translation);
    $page->setRelation('translations', new EloquentCollection([$translation, new Translation(['language_id' => 2])]));

    $site->language_id = 1;
    $site->setRelation('siteDomain', $domain);
    $site->meta = $populated ? [
        'icon' => 'icons/apple.png', 'favicon' => 'icons/favicon.ico', 'color' => '#123456',
        SiteAiDisclosure::META_KEY => SiteAiDisclosure::Marker->value,
        'meta_tags' => '<meta name="site-example" content="site" />',
        'editorial_notes' => 'Private head configuration',
    ] : [];
    $page->meta = $populated ? [
        AiDisclosure::PAGE_META_KEY => AiDisclosure::Assisted->value,
        'meta_tags' => '<meta name="page-example" content="page" />',
    ] : [];
    $theme = new Theme(['key' => 'parity', 'custom_css' => $populated ? '.public-demo { color: red; }' : '', 'meta' => $populated ? [
        'font_family' => 'Public Sans', 'font_heading_family' => 'Public Heading',
        'critical_asset' => 'resources/css/critical.css', 'assets_path' => 'build',
        'meta_tags' => '<meta name="theme-example" content="theme" />',
        'fonts' => [
            ['type' => 'url', 'url' => 'https://fonts.googleapis.com/css2?family=Public'],
            ['type' => 'url', 'url' => 'https://fonts.googleapis.com/css2?family=Public'],
            ['type' => 'url'],
            ['type' => 'local', 'name' => 'Public Local', 'files' => ['fonts/public.woff2', 'fonts/public.woff']],
        ],
    ] : []]);
    if ($populated) {
        Vite::shouldReceive('content')->with('resources/css/critical.css', 'build')->andReturn('.critical-example { display: grid; }');
    }

    $state->withLanguage($language)->withTheme($theme);
    $state->setFrontendData('runtimeManifest', FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly));
    $state->setFrontendData('renderedFrontendResources', new RenderedFrontendResourcesData($populated ? '<script src="/public-head.js"></script>' : '', '', []));
    $state->setFrontendData('mediaHints', $populated ? [new FrontendMediaHintData('/hero.jpg', mimeType: 'image/jpeg', imageSrcset: '/hero.jpg 640w', imageSizes: '100vw')] : []);

    resolve(RenderHookRegistry::class)->register(RenderHookLocation::HeadOpen, '<script>window.publicHeadOpen = true;</script>');
    resolve(RenderHookRegistry::class)->register(RenderHookLocation::HeadClose, '<meta name="close-example" content="close" />', scenario: RenderHookScenario::SeoMeta->value);

    $template = ($sections ? '@section("meta_title")<em>Section title</em>@endsection @section("meta")<meta name="section-example" content="section" />@endsection @push("styles")<style>.stack-example { display: block; }</style>@endpush ' : '')
        . '<x-capell::app.head :livewire-enabled="false" />';
    $payloads = [];
    view()->composer('capell::public.head', function (View $view) use (&$payloads): void {
        $inputs = $view->getData();
        expect($inputs['renderData'])->toBeInstanceOf(PublicRenderData::class);
        foreach ($inputs as $input) {
            expect($input)->not->toBeInstanceOf(Model::class);
        }

        foreach (get_object_vars($inputs['renderData']) as $value) {
            expect(publicHeadScalarTree($value))->toBeTrue();
        }

        $payloads[] = $inputs['renderData'];
    });

    // The request bootstrap normally hydrates the settings used by the theme head hook.
    resolve(ThemeRuntimeSettings::class)->activePreset();
    $connection = DB::connection();
    $connection->enableQueryLog();
    try {
        $actual = Blade::render($template);
        expect($payloads)->toHaveCount(1)
            ->and($connection->getQueryLog())->toBe([]);
    } finally {
        $connection->disableQueryLog();
    }

    expect($actual)->not->toContain('Private head visitor')
        ->and($actual)->not->toContain('Private head configuration')
        ->and($actual)->not->toContain('data-capell-authoring')
        ->and($actual)->not->toContain('editorial_notes');

    $dom = frontendRenderedDom($actual);
    $metadata = [];
    foreach (domElements($dom, '//meta[@name or @property]') as $meta) {
        $metadata[domAttribute($meta, 'name') . domAttribute($meta, 'property')] = domAttribute($meta, 'content');
    }

    $links = [];
    foreach (domElements($dom, '//link') as $link) {
        $links[trim(domAttribute($link, 'rel') . ' ' . strtolower(domAttribute($link, 'hreflang')))][] = domAttribute($link, 'href');
    }

    $styles = implode("\n", array_map(domText(...), domElements($dom, '//style')));
    $pageTitle = $populated ? 'Latest Public site' : 'News & events | Public site';

    expect(domText(domElement($dom, '//title')))->toContain($sections ? 'Section title' : $pageTitle)
        ->and($metadata)->toMatchArray(['close-example' => 'close', 'og:title' => $sections ? 'Section title' : $pageTitle])
        ->and($links['canonical'])->toBe(['https://example.test/news'])
        ->and($actual)->toContain('window.publicHeadOpen = true;')
        ->and($metadata['section-example'] ?? null)->toBe($sections ? 'section' : null)
        ->and(str_contains($styles, '.stack-example'))->toBe($sections);

    if (! $populated) {
        expect($metadata)->not->toHaveKeys(['description'])->not->toHaveKeys(['keywords'])->not->toHaveKeys(['theme-color'])->not->toHaveKeys(['ai-disclosure'])
            ->and(array_keys($links))->toBe(['canonical']);

        return;
    }

    expect($metadata)->toMatchArray([
        'description' => 'Public description',
        'keywords' => 'arts, events',
        'theme-color' => '#123456',
        'ai-disclosure' => AiDisclosure::Assisted->value,
        'site-example' => 'site',
        'theme-example' => 'theme',
        'page-example' => 'page',
    ])
        ->and($links['alternate fr-fr'])->toBe(['https://example.test/actualites'])
        ->and($links['alternate en-gb'])->toBe(['https://example.test/news'])
        ->and($links['alternate x-default'])->toBe(['https://example.test/news'])
        // The font named twice is fetched once.
        ->and($links['stylesheet'])->toBe(['https://fonts.googleapis.com/css2?family=Public'])
        ->and($links['preload'])->toBe(['/hero.jpg'])
        ->and($links['apple-touch-icon'])->toBe([asset('storage/icons/apple.png')])
        ->and($links['icon'])->toBe([asset('storage/icons/favicon.ico')])
        ->and(domCount($dom, '//script[@src="/public-head.js"]'))->toBe(1)
        ->and($styles)->toContain(
            '.critical-example { display: grid; }',
            '.public-demo { color: red; }',
            'Public Sans',
            'Public Heading',
            'Public Local',
            asset('storage/fonts/public.woff2'),
        );
})->with(['anonymous' => false, 'signed in' => true])->with(['minimal' => false, 'populated' => true])->with(['defaults' => false, 'sections and stacks' => true]);

function publicHeadScalarTree(mixed $value): bool
{
    if (is_array($value)) {
        return array_all($value, publicHeadScalarTree(...));
    }

    return $value === null || is_scalar($value);
}
