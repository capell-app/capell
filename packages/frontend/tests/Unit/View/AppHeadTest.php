<?php

declare(strict_types=1);

use Capell\Core\Data\Rendering\Assets\FrontendResourceContributionData;
use Capell\Core\Data\Rendering\Assets\FrontendResourceData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Frontend\Actions\RenderCustomHeadAction;
use Capell\Frontend\Actions\ResolveFrontendResourcePlanAction;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\PublicResourceSourceData;
use Capell\Frontend\Data\Assets\RenderedFrontendResourcesData;
use Capell\Frontend\Data\FrontendContext;
use Capell\Frontend\Data\FrontendMediaHintData;
use Capell\Frontend\Facades\Frontend;
use Capell\Tests\Support\ScriptFixture;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Livewire\Blaze\BlazeManager;
use Livewire\Blaze\BlazeServiceProvider;

it('ignores non string translation meta values in the public head', function (): void {
    $language = Language::factory()->createOne();
    $theme = Theme::factory()->defaultMeta()->create();
    $site = Site::factory()
        ->language($language)
        ->theme($theme)
        ->withTranslations($language, ['title' => 'Example Site'])
        ->create();
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Example Page'])
        ->create();

    $site->load(['language', 'siteDomain', 'siteDomains', 'translation']);
    $page->load(['pageUrl', 'pageUrls.language', 'pageUrls.siteDomain', 'translation']);
    $page->translation->meta = [
        'description' => ['nested' => true],
        'keywords' => (object) ['nested' => true],
        'title' => ['nested' => true],
    ];
    $page->translation->meta_title = ['nested' => true];
    $page->translation->meta_description = ['nested' => true];
    $page->translation->meta_keywords = (object) ['nested' => true];

    $runtimeManifest = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $resourcePlan = new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty'));

    Frontend::swap(new FrontendContext(
        site: $site,
        language: $language,
        page: $page,
        layout: $layout,
        theme: $theme,
        params: [
            'resourcePlan' => $resourcePlan,
            'runtimeManifest' => $runtimeManifest,
        ],
        slug: null,
    ));

    $html = Blade::render(
        '<x-capell::app.head :livewire-enabled="false" :resource-plan="$resourcePlan" />',
        ['resourcePlan' => $resourcePlan],
    );

    expect($html)->toContain('<title>')
        ->and($html)->toContain('Example Page')
        ->and($html)->toContain('Example Site')
        ->and($html)->not->toContain('name="description"')
        ->and($html)->not->toContain('name="keywords"')
        ->and($html)->not->toContain('Array');
});

it('prints a description made from the page text once coded, and keeps a spelled-out tag harmless', function (string $content, string $expected): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->language($language)->theme(Theme::factory()->defaultMeta()->create())->withTranslations($language)->create();
    $page = Page::factory()->site($site)->withTranslations($language, ['content' => $content, 'meta' => []])->create();
    $site->load(['language', 'siteDomain', 'siteDomains', 'translation', 'theme']);
    $page->load(['pageUrl', 'pageUrls.language', 'pageUrls.siteDomain', 'translation', 'layout']);
    $resourcePlan = new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty'));

    Frontend::swap(new FrontendContext(
        site: $site,
        language: $language,
        page: $page,
        layout: $page->layout,
        theme: $site->theme,
        params: [
            'resourcePlan' => $resourcePlan,
            'runtimeManifest' => FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
        ],
        slug: null,
    ));

    $html = Blade::render('<x-capell::app.head :livewire-enabled="false" :resource-plan="$resourcePlan" />', ['resourcePlan' => $resourcePlan]);
    preg_match_all('/<meta\s+(?:name|property)="(description|og:description|twitter:description)"\s+content="([^"]*)"/', $html, $found);

    expect(array_combine($found[1], $found[2]))->toEqualCanonicalizing(array_fill_keys(['description', 'og:description', 'twitter:description'], $expected))
        ->and($html)->not->toContain('&amp;amp;')
        ->and($html)->not->toContain('<script>alert');
})->with([
    'an ampersand' => ['<p>Hollin &amp; Rudge fit stoves.</p>', 'Hollin &amp; Rudge fit stoves.'],
    'a tag in words' => ['<p>Write &lt;script&gt;alert(1)&lt;/script&gt; "here".</p>', 'Write alert(1) &quot;here&quot;.'],
]);

it('renders static theme css assets without requiring a vite manifest entry', function (): void {
    $language = Language::factory()->createOne();
    $theme = Theme::factory()->defaultMeta()->create();
    $site = Site::factory()
        ->language($language)
        ->theme($theme)
        ->withTranslations($language, ['title' => 'Example Site'])
        ->create();
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Example Page'])
        ->create();

    $site->load(['language', 'siteDomain', 'siteDomains', 'translation']);
    $page->load(['pageUrl', 'pageUrls.language', 'pageUrls.siteDomain', 'translation']);

    $runtimeManifest = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $resourcePlan = ResolveFrontendResourcePlanAction::run([
        new FrontendResourceContributionData(FrontendResourceData::style(
            'capell-app/theme:saas',
            'capell-app/theme',
            new PublicResourceSourceData('vendor/capell/themes/saas.css'),
        )),
    ]);

    Frontend::swap(new FrontendContext(
        site: $site,
        language: $language,
        page: $page,
        layout: $layout,
        theme: $theme,
        params: [
            'resourcePlan' => $resourcePlan,
            'runtimeManifest' => $runtimeManifest,
        ],
        slug: null,
    ));

    $html = Blade::render(
        '<x-capell::app.head :livewire-enabled="false" :resource-plan="$resourcePlan" />',
        ['resourcePlan' => $resourcePlan],
    );
    $appUrl = rtrim((string) config('app.url'), '/');

    expect($html)->toContain('href="' . $appUrl . '/vendor/capell/themes/saas.css"')
        ->and($html)->not->toContain('@vite');
});

it('delegates public resource rendering through the resource plan renderer contract', function (): void {
    $language = Language::factory()->createOne();
    $theme = Theme::factory()->defaultMeta()->create();
    $site = Site::factory()
        ->language($language)
        ->theme($theme)
        ->withTranslations($language, ['title' => 'Example Site'])
        ->create();
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Example Page'])
        ->create();

    $site->load(['language', 'siteDomain', 'siteDomains', 'translation']);
    $page->load(['pageUrl', 'pageUrls.language', 'pageUrls.siteDomain', 'translation']);

    $runtimeManifest = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $resourcePlan = ResolveFrontendResourcePlanAction::run([
        new FrontendResourceContributionData(FrontendResourceData::style(
            'capell-app/theme:saas',
            'capell-app/theme',
            new PublicResourceSourceData('vendor/capell/themes/saas.css'),
        )),
    ]);

    app()->instance(FrontendResourcePlanRenderer::class, new class implements FrontendResourcePlanRenderer
    {
        public function render(FrontendResourcePlanData $plan, FrontendResourceContextData $context): RenderedFrontendResourcesData
        {
            expect($plan->headResources)->toHaveCount(1)
                ->and($context->layout)->not()->toBeNull()
                ->and($context->theme)->not()->toBeNull();

            return new RenderedFrontendResourcesData('<meta name="asset-renderer-contract" content="used">', '', []);
        }
    });

    Frontend::swap(new FrontendContext(
        site: $site,
        language: $language,
        page: $page,
        layout: $layout,
        theme: $theme,
        params: [
            'resourcePlan' => $resourcePlan,
            'runtimeManifest' => $runtimeManifest,
        ],
        slug: null,
    ));

    $html = Blade::render(
        '<x-capell::app.head :livewire-enabled="false" :resource-plan="$resourcePlan" />',
        ['resourcePlan' => $resourcePlan],
    );

    expect($html)
        ->toContain('<meta name="asset-renderer-contract" content="used">')
        ->not->toContain('vendor/capell/themes/saas.css');
});

it('renders body-end resources supplied by the public resource renderer', function (): void {
    $renderedResources = new RenderedFrontendResourcesData(
        headHtml: '',
        bodyEndHtml: '<script src="/assets/gallery.js"></script>',
        lazyRuntimePayload: [['id' => 'gallery']],
    );
    bindAppHeadTestContext(['renderedFrontendResources' => $renderedResources]);

    $params = Frontend::params();
    $html = View::file(
        dirname(__DIR__, 3) . '/resources/views/app.blade.php',
        [
            'language' => Frontend::language(),
            'layout' => Frontend::layout(),
            'pageRecord' => Frontend::page(),
            'theme' => Frontend::theme(),
            'resourcePlan' => $params['resourcePlan'],
            'runtimeManifest' => $params['runtimeManifest'],
            'slot' => new HtmlString('<main>Rendered page</main>'),
        ],
    )->render();

    expect($html)
        ->toContain('<script src="/assets/gallery.js"></script>')
        ->toContain('data-capell-widget-assets')
        ->toContain('{"id":"gallery"}');
});

it('renders responsive lcp preload attributes', function (): void {
    bindAppHeadTestContext([
        'mediaHints' => [
            new FrontendMediaHintData(
                url: 'https://example.test/hero-large.webp',
                imageSrcset: implode(', ', [
                    'https://example.test/hero-small.webp 640w',
                    'https://example.test/hero-large.webp 2560w',
                ]),
                imageSizes: '100vw',
            ),
        ],
    ]);

    $html = Blade::render('<x-capell::app.head :livewire-enabled="false" />');

    expect($html)
        ->toContain('imagesrcset="https://example.test/hero-small.webp 640w, https://example.test/hero-large.webp 2560w"')
        ->toContain('imagesizes="100vw"');
});

it('uses swap rendering for local theme fonts', function (): void {
    $theme = Theme::factory()->defaultMeta()->create();
    $theme->setAttribute('meta', [
        ...$theme->meta,
        'fonts' => [[
            'type' => 'local',
            'name' => 'Inter',
            'files' => ['fonts/inter.woff2'],
            'style' => 'normal',
            'weight' => '400',
        ]],
    ]);

    bindAppHeadTestContext(theme: $theme);

    $html = Blade::render('<x-capell::app.head :livewire-enabled="false" />');

    expect($html)
        ->toContain("font-family: 'Inter'")
        ->toContain('font-display: swap');
});

it('encodes theme font paths so they cannot leave the css url or the style element', function (): void {
    $theme = Theme::factory()->defaultMeta()->create();
    $theme->setAttribute('meta', [
        ...$theme->meta,
        'fonts' => [
            [
                'type' => 'local',
                'name' => 'Inter',
                'files' => ["fonts/x.woff2');}</style><script>alert(1)</script><style>a{b:url('", "fonts/bad\nline.woff2", 'fonts/good.woff2'],
                'style' => 'normal',
                'weight' => '400',
            ],
            [
                'type' => 'local',
                'name' => 'Broken',
                'files' => ["fonts/only\0bad.woff2"],
            ],
        ],
    ]);

    bindAppHeadTestContext(theme: $theme);

    $html = Blade::render('<x-capell::app.head :livewire-enabled="false" />');

    expect($html)
        ->toContain('fonts/good.woff2')
        ->toContain('fonts/x.woff2%27%29;}%3C/style%3E%3Cscript%3Ealert%281%29%3C/script%3E')
        ->not->toContain('<script>alert(1)')
        ->not->toContain("x.woff2')")
        ->not->toContain('fonts/bad')
        ->not->toContain('fonts/only')
        ->not->toContain('Broken');
});

it('restores Blaze when custom head rendering fails', function (): void {
    app()->register(BlazeServiceProvider::class);

    $blaze = resolve(BlazeManager::class);
    $blaze->enable();

    $views = new ScriptFixture;
    $views->write('components/app/head/custom.blade.php', "@php throw new RuntimeException('Custom head render failed.'); @endphp");
    View::prependNamespace('capell', $views->root);

    try {
        expect(fn (): string => RenderCustomHeadAction::run('', null, null))
            ->toThrow('Custom head render failed.')
            ->and($blaze->isEnabled())->toBeTrue();
    } finally {
        $views->close();
    }
});

/** @param array<string, mixed> $params */
function bindAppHeadTestContext(array $params = [], ?Theme $theme = null): void
{
    $language = Language::factory()->createOne();
    $theme ??= Theme::factory()->defaultMeta()->create();
    $site = Site::factory()
        ->language($language)
        ->theme($theme)
        ->withTranslations($language, ['title' => 'Example Site'])
        ->create();
    $layout = Layout::factory()->site($site)->create();
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Example Page'])
        ->create();

    $site->load(['language', 'siteDomain', 'siteDomains', 'translation']);
    $page->load(['pageUrl', 'pageUrls.language', 'pageUrls.siteDomain', 'translation']);

    $runtimeManifest = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $resourcePlan = new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty'));

    Frontend::swap(new FrontendContext(
        site: $site,
        language: $language,
        page: $page,
        layout: $layout,
        theme: $theme,
        params: [
            'resourcePlan' => $resourcePlan,
            'runtimeManifest' => $runtimeManifest,
            ...$params,
        ],
        slug: null,
    ));
}
