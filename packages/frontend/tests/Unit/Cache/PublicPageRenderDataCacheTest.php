<?php

declare(strict_types=1);

use Capell\Core\Actions\PublicRead\RecordPublicReadEligibilityChangeAction;
use Capell\Core\Contracts\PublicRead\EvaluatesPublicPageReadCandidatesIndividually;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Data\Rendering\FrontendResourceContextData;
use Capell\Core\Data\Rendering\FrontendRuntimeManifestData;
use Capell\Core\Enums\CacheTime;
use Capell\Core\Enums\Rendering\RenderingStrategyEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Core\ThemeStudio\Preview\ThemePreviewContext;
use Capell\Frontend\Actions\BuildPublicPageRenderDataAction;
use Capell\Frontend\Contracts\FrontendResourceSelectionPolicy;
use Capell\Frontend\Contracts\PublicContentWidgetPayloadBuilder;
use Capell\Frontend\Contracts\PublicRenderDataContributor;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Data\Assets\FrontendResourcePlanData;
use Capell\Frontend\Data\Assets\FrontendResourceSelectionData;
use Capell\Frontend\Data\FrontendRenderContextData;
use Capell\Frontend\Data\PublicPageRenderData;
use Capell\Frontend\Data\PublicRenderDataCacheDependencyData;
use Capell\Frontend\Data\PublicRenderDataContributionData;
use Capell\Frontend\Data\PublicRenderDataContributionMetadataData;
use Capell\Frontend\Enums\FrontendRenderAudience;
use Capell\Frontend\Support\Cache\PublicPageRenderDataCache;
use Capell\Frontend\Support\Cache\PublicRenderDataCacheDependencyRegistry;
use Capell\Frontend\Support\Cache\RenderedModelChangeLog;
use Capell\Frontend\Support\ModelServing\NullRenderedModelTracker;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Frontend\Tests\Fixtures\RecordingRenderedModelTracker;
use Carbon\CarbonInterval;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

it('keeps render data of another page, site, language or strategy apart', function (): void {
    $page = Page::factory()
        ->withTranslations()
        ->createOne();
    $values = [
        'page' => $page,
        'site' => Site::query()->findOrFail((int) $page->site_id),
        'language' => Language::query()->findOrFail((int) $page->translations->first()->language_id),
        'layout' => Layout::query()->find($page->layout_id),
        'theme' => null,
        'runtimeManifest' => FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    ];
    $keyFor = static fn (array $changes = []): ?string => resolve(PublicPageRenderDataCache::class)
        ->keyForContext(new FrontendRenderContextData(...[...$values, ...$changes]));

    // Same words and dates, so only the identity tells the two apart.
    $copyOf = static fn (Model $record): Model => (clone $record)->setAttribute('id', $record->getKey() + 1000);

    expect($keyFor())->toBeString()->toBe($keyFor())
        ->and($keyFor(['page' => $copyOf($values['page'])]))->toBeString()->not->toBe($keyFor())
        ->and($keyFor(['site' => $copyOf($values['site'])]))->toBeString()->not->toBe($keyFor())
        ->and($keyFor(['language' => $copyOf($values['language'])]))->toBeString()->not->toBe($keyFor())
        ->and($keyFor(['runtimeManifest' => FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::FullLivewire)]))->toBeString()->not->toBe($keyFor());
});

it('keeps render data cache entries separate per request origin and retires every origin on invalidation', function (): void {
    $page = Page::factory()
        ->withTranslations()
        ->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: Layout::query()->find($page->layout_id),
        theme: $site->theme,
        runtimeManifest: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );
    $cache = resolve(PublicPageRenderDataCache::class);
    $keyFor = static fn (string $url): ?string => (function () use ($cache, $context, $url): ?string {
        app()->instance('request', Request::create($url));

        return $cache->keyForContext($context);
    })();

    $first = $keyFor('https://one.example.test/page');

    expect($keyFor('https://one.example.test/other'))->toBe($first)
        ->and($keyFor('https://two.example.test/page'))->not->toBe($first)
        ->and($keyFor('http://one.example.test/page'))->not->toBe($first);

    $cache->invalidate($page::class, (int) $page->getKey(), (int) $site->getKey(), (int) $language->getKey());

    expect($keyFor('https://one.example.test/page'))->not->toBe($first);
});

it('isolates render data cache entries for theme previews', function (): void {
    $page = Page::factory()
        ->withTranslations()
        ->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: Layout::query()->find($page->layout_id),
        theme: $site->theme,
        runtimeManifest: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );
    $cache = resolve(PublicPageRenderDataCache::class);
    $defaultKey = $cache->keyForContext($context);

    app()->instance(ThemePreviewContext::class, new ThemePreviewContext(
        themeKey: 'brutalist',
        presetKey: 'brutalist',
        previewing: true,
    ));
    $brutalistKey = $cache->keyForContext($context);

    app()->instance(ThemePreviewContext::class, new ThemePreviewContext(
        themeKey: 'brutalist',
        presetKey: 'negative',
        previewing: true,
    ));
    $negativeKey = $cache->keyForContext($context);

    expect($defaultKey)->not->toBe($brutalistKey)
        ->and($brutalistKey)->not->toBe($negativeKey);
});

it('remembers public page render data when the render data cache is enabled', function (): void {
    config()->set('cache.default', 'array');
    config()->set('capell-frontend.public_render_data_cache', true);

    $page = Page::factory()
        ->withTranslations()
        ->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $runtime = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: Layout::query()->find($page->layout_id),
        theme: $site->theme,
        runtimeManifest: $runtime,
    );
    $calls = 0;

    $builder = function () use (&$calls, $runtime): PublicPageRenderData {
        $calls++;

        return new PublicPageRenderData(
            layoutGraph: null,
            runtimeManifest: $runtime,
            resourcePlan: new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty')),
            surrogateKeys: [],
        );
    };

    $cache = resolve(PublicPageRenderDataCache::class);

    $first = $cache->remember($context, $builder);
    $second = $cache->remember($context, $builder);

    expect($first)->toBeInstanceOf(PublicPageRenderData::class)
        ->and($second)->toBeInstanceOf(PublicPageRenderData::class)
        ->and($calls)->toBe(1);
});

it('builds render data on every request for a page whose type is never cached', function (bool $typeLoaded): void {
    config()->set('cache.default', 'array');
    config()->set('capell-frontend.public_render_data_cache', true);

    $type = Blueprint::factory()->page()->meta(['cache_time' => CacheTime::Never->value])->createOne();
    $page = Page::query()->with('translations')->whereKey(Page::factory()
        ->type($type)
        ->withTranslations()
        ->createOne()
        ->getKey())->sole();
    if ($typeLoaded) {
        $page->load('blueprint');
    }

    expect($page->relationLoaded('blueprint'))->toBe($typeLoaded);
    $language = Language::query()->findOrFail((int) $page->translations->firstOrFail()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $runtime = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: Layout::query()->find($page->layout_id),
        theme: $site->theme,
        runtimeManifest: $runtime,
    );
    $visitors = ['first visitor', 'second visitor'];

    $builder = function () use (&$visitors, $runtime): PublicPageRenderData {
        return new PublicPageRenderData(
            layoutGraph: null,
            runtimeManifest: $runtime,
            resourcePlan: new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty')),
            surrogateKeys: [(string) array_shift($visitors)],
        );
    };

    $cache = resolve(PublicPageRenderDataCache::class);

    expect($cache->remember($context, $builder)->surrogateKeys)->toBe(['first visitor'])
        ->and($cache->remember($context, $builder)->surrogateKeys)->toBe(['second visitor'])
        ->and($cache->keyForContext($context))->toBeNull();
})->with(['type loaded with the page' => true, 'type not loaded with the page' => false]);

it('does not rebuild contributor values on a warm cache hit', function (): void {
    config()->set('cache.default', 'array');
    config()->set('capell-frontend.public_render_data_cache', true);

    $page = Page::factory()->withTranslations()->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: Layout::query()->find($page->layout_id),
        theme: $site->theme,
        runtimeManifest: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );
    $contributeCalls = 0;

    resolve(PublicRenderDataContributorRegistry::class)->register(new class($contributeCalls) implements PublicRenderDataContributor
    {
        public function __construct(private int &$contributeCalls) {}

        public function key(): string
        {
            return 'warm-hit';
        }

        public function supports(FrontendRenderContextData $context): bool
        {
            return true;
        }

        public function metadata(FrontendRenderContextData $context): PublicRenderDataContributionMetadataData
        {
            return new PublicRenderDataContributionMetadataData('warm-hit-v1');
        }

        public function contribute(FrontendRenderContextData $context): PublicRenderDataContributionData
        {
            $this->contributeCalls++;

            return new PublicRenderDataContributionData((object) ['value' => 'built']);
        }

        public function cacheDependencyModelTypes(): array
        {
            return [];
        }
    });

    $cache = resolve(PublicPageRenderDataCache::class);
    $builder = static fn (): PublicPageRenderData => BuildPublicPageRenderDataAction::run($context);

    $cache->remember($context, $builder);
    $cache->remember($context, $builder);

    expect($contributeCalls)->toBe(1);
});

it('builds again a render made outside a visit when a record it was given changes', function (Closure $record): void {
    $this->freezeTime();
    config()->set('cache.default', 'array');
    config()->set('capell-frontend.public_render_data_cache', true);

    $page = Page::factory()->withTranslations()->createOne();
    $site = Site::query()->findOrFail((int) $page->site_id);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: Language::query()->findOrFail((int) $page->translations->first()->language_id),
        layout: Layout::query()->find($page->layout_id),
        theme: $site->theme,
        runtimeManifest: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );
    $builds = 0;
    $visit = static function () use ($context, &$builds): void {
        resolve(CapellCacheManager::class)->flushLocalCache();
        resolve(PublicPageRenderDataCache::class)->remember($context, static function () use ($context, &$builds): PublicPageRenderData {
            $builds++;

            return BuildPublicPageRenderDataAction::run($context);
        });
    };
    $visit();
    $visit();
    expect($builds)->toBe(1);

    // In the same second, so the dates in the key are the same: only the record itself can tell.
    resolve(RenderedModelChangeLog::class)->record($record($context));
    $visit();

    expect($builds)->toBe(2);
})->with([
    'page' => [fn (FrontendRenderContextData $context): ?Model => $context->page instanceof Model ? $context->page : null],
    'site' => [fn (FrontendRenderContextData $context): ?Model => $context->site],
    'language' => [fn (FrontendRenderContextData $context): ?Model => $context->language],
    'layout' => [fn (FrontendRenderContextData $context): ?Model => $context->layout],
    'theme' => [fn (FrontendRenderContextData $context): ?Model => $context->theme],
]);

it('renders hydrated cached contributor data in Blade without public-view queries or internals', function (): void {
    config()->set('cache.default', 'array');
    config()->set('capell-frontend.public_render_data_cache', true);

    $page = Page::factory()->withTranslations()->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: Layout::query()->find($page->layout_id),
        theme: $site->theme,
        runtimeManifest: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly),
    );

    resolve(PublicRenderDataContributorRegistry::class)->register(new class implements PublicRenderDataContributor
    {
        public function key(): string
        {
            return 'fixture.catalogue';
        }

        public function supports(FrontendRenderContextData $context): bool
        {
            return true;
        }

        public function metadata(FrontendRenderContextData $context): PublicRenderDataContributionMetadataData
        {
            return new PublicRenderDataContributionMetadataData('catalogue-v1');
        }

        public function contribute(FrontendRenderContextData $context): PublicRenderDataContributionData
        {
            return new PublicRenderDataContributionData((object) [
                'products' => [(object) ['name' => 'Tea', 'price' => '4.00']],
            ]);
        }

        public function cacheDependencyModelTypes(): array
        {
            return [];
        }
    });

    $renderData = resolve(PublicPageRenderDataCache::class)->remember(
        $context,
        static fn (): PublicPageRenderData => BuildPublicPageRenderDataAction::run($context),
    );
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    $html = Blade::render(
        '<article>{{ $renderData->extensionData(\'fixture.catalogue\')->products[0]->name }}</article>',
        ['renderData' => $renderData],
    );

    expect($html)->toContain('<article>Tea</article>')
        ->and($queries)->toBe(0);

    foreach (['admin', 'permission', 'package', 'Capell\\', 'field_path', 'signed'] as $forbidden) {
        expect($html)->not->toContain($forbidden);
    }
});

it('retains both destinations when the same model is registered repeatedly', function (): void {
    config()->set('cache.default', 'array');
    $model = Page::factory()->createOne();
    $dependency = PublicRenderDataCacheDependencyData::forModel($model);
    $registry = resolve(PublicRenderDataCacheDependencyRegistry::class);

    $registry->register($dependency, 'render-page-a');
    $registry->register($dependency, 'render-page-b');

    expect(collect($registry->rulesFor($model))->pluck('cacheKey')->all())
        ->toBe(['render-page-a', 'render-page-b']);
});

it('isolates dependency indexes by the Capell cache host namespace', function (): void {
    config()->set('cache.default', 'array');
    $model = Page::factory()->createOne();
    $dependency = PublicRenderDataCacheDependencyData::forModel($model);
    $registry = resolve(PublicRenderDataCacheDependencyRegistry::class);

    config()->set('app.url', 'https://tenant-a.example.test');
    $registry->register($dependency, 'tenant-a-render');

    config()->set('app.url', 'https://tenant-b.example.test');
    expect($registry->rulesFor($model))->toBe([]);

    config()->set('app.url', 'https://tenant-a.example.test');
    expect(collect($registry->rulesFor($model))->pluck('cacheKey')->all())->toBe(['tenant-a-render']);
});

it('changes cache keys and entries when the optional payload schema fingerprint changes', function (): void {
    config()->set('cache.default', 'array');
    config()->set('capell-frontend.public_render_data_cache', true);

    $fingerprintedBuilder = new class implements PublicContentWidgetPayloadBuilder
    {
        public string $version = 'schema-v1';

        public function fingerprint(): string
        {
            return $this->version;
        }

        public function build(FrontendRenderContextData $context): array
        {
            return [];
        }
    };
    app()->instance(PublicContentWidgetPayloadBuilder::class, $fingerprintedBuilder);

    $page = Page::factory()->withTranslations()->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $runtime = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: Layout::query()->find($page->layout_id),
        theme: $site->theme,
        runtimeManifest: $runtime,
    );
    $cache = resolve(PublicPageRenderDataCache::class);
    $firstKey = $cache->keyForContext($context);
    $calls = 0;
    $factory = function () use (&$calls, $runtime): PublicPageRenderData {
        $calls++;

        return new PublicPageRenderData(
            null,
            $runtime,
            new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty')),
            [],
        );
    };

    $cache->remember($context, $factory);
    $cache->remember($context, $factory);

    $fingerprintedBuilder->version = 'schema-v2';
    $secondKey = $cache->keyForContext($context);
    $cache->remember($context, $factory);

    expect($firstKey)->not->toBe($secondKey)
        ->and($calls)->toBe(2);
});

it('builds the render data again after a page render entry is invalidated', function (): void {
    config()->set('cache.default', 'array');

    $page = Page::factory()
        ->withTranslations()
        ->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $runtime = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $context = new FrontendRenderContextData(
        page: $page,
        site: $site,
        language: $language,
        layout: Layout::query()->find($page->layout_id),
        theme: $site->theme,
        runtimeManifest: $runtime,
    );
    $cache = resolve(PublicPageRenderDataCache::class);

    $calls = 0;
    $builder = static function () use (&$calls, $runtime): PublicPageRenderData {
        $calls++;

        return new PublicPageRenderData(
            layoutGraph: null,
            runtimeManifest: $runtime,
            resourcePlan: new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty')),
            surrogateKeys: ['build-' . $calls],
        );
    };

    expect($cache->remember($context, $builder)->surrogateKeys)->toBe(['build-1'])
        ->and($cache->remember($context, $builder)->surrogateKeys)->toBe(['build-1']);

    $cache->invalidate(Page::class, $page->id, $site->id, $language->id);

    expect($cache->remember($context, $builder)->surrogateKeys)->toBe(['build-2']);
});

it('never reads or populates public render data entries from the preview audience', function (): void {
    config()->set('cache.default', 'array');
    config()->set('capell-frontend.public_render_data_cache', true);

    $page = Page::factory()->withTranslations()->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $context = new FrontendRenderContextData($page, $site, $language, Layout::query()->find($page->layout_id), $site->theme, runtimeManifest: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly));
    $cache = resolve(PublicPageRenderDataCache::class);
    $state = resolve(FrontendState::class);
    $calls = 0;
    $builder = function () use (&$calls, $context): PublicPageRenderData {
        $calls++;

        return new PublicPageRenderData(
            layoutGraph: null,
            runtimeManifest: $context->runtimeManifest,
            resourcePlan: new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', (string) $calls)),
            surrogateKeys: [],
        );
    };
    $public = $cache->remember($context, $builder);
    $state->setFrontendData('renderAudience', FrontendRenderAudience::Preview);
    $firstPreview = $cache->remember($context, $builder);
    $secondPreview = $cache->remember($context, $builder);
    expect($calls)->toBe(3)->and($firstPreview)->not->toBe($public)->and($secondPreview)->not->toBe($firstPreview);
    $state->setFrontendData('renderAudience', FrontendRenderAudience::Public);
    expect($cache->remember($context, $builder))->toEqual($public)->and($calls)->toBe(3);
});

it('changes render data cache identity when a resource selection policy is registered', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $context = new FrontendRenderContextData($page, $site, $language, Layout::query()->find($page->layout_id), $site->theme, runtimeManifest: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly));
    $cache = resolve(PublicPageRenderDataCache::class);
    $before = $cache->keyForContext($context);
    app()->instance('test-cache-selection-policy', new class implements FrontendResourceSelectionPolicy
    {
        #[Override]
        public function select(FrontendResourceContextData $context, FrontendResourceSelectionData $selection): FrontendResourceSelectionData
        {
            return $selection;
        }
    });
    app()->tag('test-cache-selection-policy', FrontendResourceSelectionPolicy::TAG);

    $after = $cache->keyForContext($context);
    expect($after)->not->toBe($before)
        ->and($cache->keyForContext($context))->toBe($after);
});

/**
 * A listing page whose cached render data shows another page.
 *
 * @return array{context: FrontendRenderContextData, embedded: Page, builder: Closure(): PublicPageRenderData, calls: ArrayObject<int, int>}
 */
function publicRenderDataListingThatShowsAnotherPage(): array
{
    config()->set('cache.default', 'array');
    config()->set('capell-frontend.public_render_data_cache', true);

    $listing = Page::factory()->withTranslations()->createOne();
    $language = Language::query()->findOrFail((int) $listing->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $listing->site_id);
    $embedded = Page::factory()->site($site)->withTranslations($language)->createOne();
    $runtime = FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly);
    $context = new FrontendRenderContextData(
        page: $listing,
        site: $site,
        language: $language,
        layout: Layout::query()->find($listing->layout_id),
        theme: $site->theme,
        runtimeManifest: $runtime,
    );
    /** @var ArrayObject<int, int> $calls */
    $calls = new ArrayObject;

    $builder = function () use ($calls, $runtime, $embedded): PublicPageRenderData {
        $calls->append(1);
        // Rendering the listing loads the page it shows, translations included.
        resolve(RenderedModelTracker::class)->track(Page::query()->with('translations')->findOrFail($embedded->getKey()));

        return new PublicPageRenderData(
            layoutGraph: null,
            runtimeManifest: $runtime,
            resourcePlan: new FrontendResourcePlanData([], [], [], [], [], [], [], hash('sha256', 'empty')),
            surrogateKeys: [],
        );
    };

    return ['context' => $context, 'embedded' => $embedded, 'builder' => $builder, 'calls' => $calls];
}

it('serves two visits that build the same page at once', function (string $address, int $longestWait): void {
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    $listing = publicRenderDataListingThatShowsAnotherPage();
    $cache = resolve(PublicPageRenderDataCache::class);
    $second = null;
    $waited = null;

    $first = $cache->remember($listing['context'], function () use ($listing, $cache, $address, &$second, &$waited): PublicPageRenderData {
        // The other visitor arrives while this page is still being built.
        $request = resolve('request');
        app()->instance('request', Request::create($address));
        resolve(CapellCacheManager::class)->flushLocalCache();
        $arrived = now();
        $second = $cache->remember($listing['context'], $listing['builder']);
        $waited = $arrived->diffInSeconds(now());
        app()->instance('request', $request);

        return $listing['builder']();
    });

    expect($first)->toBeInstanceOf(PublicPageRenderData::class)
        ->and($second)->toBeInstanceOf(PublicPageRenderData::class)
        ->and($waited)->toBeLessThanOrEqual($longestWait);
})->with([
    'at the same address' => ['http://localhost/', 5],
    'at another address of the site' => ['https://www.example.test/', 0],
]);

/**
 * Serve visits to one page that arrive while it is being built, on a clock of their own.
 *
 * @param  list<int>  $arrivals  The second each visit arrives.
 * @return array{pages: list<mixed>, servedAt: list<float>, builds: int}
 */
function visitsToASlowPage(array $arrivals, int $buildSeconds): array
{
    $listing = publicRenderDataListingThatShowsAnotherPage();
    $cache = resolve(PublicPageRenderDataCache::class);
    $opened = now()->toImmutable();
    $second = 0.0;
    $builds = 0;
    $pages = [];
    $servedAt = [];
    $visits = [];

    // A visit that sleeps lets the others go on, as separate requests do.
    Sleep::fake();
    Sleep::whenFakingSleep(static fn (CarbonInterval $duration): mixed => Fiber::suspend($duration->totalSeconds));

    foreach (array_keys($arrivals) as $number) {
        $visits[$number] = new Fiber(function () use ($number, $listing, $cache, $buildSeconds, &$second, &$builds, &$pages, &$servedAt): void {
            resolve(CapellCacheManager::class)->flushLocalCache();
            $pages[$number] = $cache->remember($listing['context'], function () use ($listing, $buildSeconds, &$builds): PublicPageRenderData {
                $builds++;
                Sleep::for($buildSeconds)->seconds();

                return $listing['builder']();
            });
            $servedAt[$number] = $second;
        });
    }

    $wakesAt = array_map(floatval(...), $arrivals);

    while ($wakesAt !== []) {
        $second = min($wakesAt);
        $number = array_search($second, $wakesAt, true);
        Date::setTestNow($opened->addMilliseconds((int) round($second * 1000)));
        $sleeps = $visits[$number]->isStarted() ? $visits[$number]->resume() : $visits[$number]->start();
        $wakesAt[$number] = $second + $sleeps;

        if ($visits[$number]->isTerminated()) {
            unset($wakesAt[$number]);
        }
    }

    ksort($pages);
    ksort($servedAt);

    return ['pages' => array_values($pages), 'servedAt' => array_values($servedAt), 'builds' => $builds];
}

it('lets one late visit build a slow page while the others wait for the first copy', function (array $arrivals): void {
    // Bug caught: every visit that had waited five seconds built the page too, all at once.
    $visits = visitsToASlowPage($arrivals, buildSeconds: 8);

    expect($visits['builds'])->toBe(2)
        ->and($visits['pages'])->toHaveCount(count($arrivals))->each->toBeInstanceOf(PublicPageRenderData::class)
        // The first copy is stored in the eighth second, and whoever waits looks four times a second.
        ->and(max(array_slice($visits['servedAt'], 2)))->toBeLessThanOrEqual(8.5);
})->with([
    'three visits' => [[0, 1, 2]],
    'ten visits' => [[0, 1, 1, 2, 2, 3, 4, 5, 6, 7]],
]);

it('does not count a visit that waited for another as a failure of the cache store', function (): void {
    visitsToASlowPage([0, 1], buildSeconds: 8);

    expect(resolve(CapellCacheManager::class)->runtimeDiagnostics()->backendFailureCount)->toBe(0);
});

it('serves every visit to a page that takes longer to build than a visit may wait', function (): void {
    $visits = visitsToASlowPage([0, 1, 2, 3], buildSeconds: 60);

    expect($visits['pages'])->toHaveCount(4)->each->toBeInstanceOf(PublicPageRenderData::class)
        // The longest wait, and then a build of its own.
        ->and(max($visits['servedAt']))->toBeLessThanOrEqual(3 + 31 + 60);
});

it('declares every model a cached render shows when the next request is served from cache', function (): void {
    $listing = publicRenderDataListingThatShowsAnotherPage();
    $cache = resolve(PublicPageRenderDataCache::class);
    app()->instance(RenderedModelTracker::class, new RecordingRenderedModelTracker);

    $cache->remember($listing['context'], $listing['builder']);

    // The next request starts with nothing tracked and is served from the cached render data.
    $nextRequest = new RecordingRenderedModelTracker;
    app()->instance(RenderedModelTracker::class, $nextRequest);

    $renderData = $cache->remember($listing['context'], $listing['builder']);

    $embedded = $listing['embedded'];
    $translationKeys = $embedded->translations->map(fn (Model $translation): string => (string) $translation->getKey())->all();

    expect($listing['calls'])->toHaveCount(1)
        ->and($renderData)->toBeInstanceOf(PublicPageRenderData::class)
        ->and($nextRequest->keysFor($embedded))->toBe([(string) $embedded->getKey()])
        ->and($translationKeys)->not->toBeEmpty()
        ->and($nextRequest->keysFor($embedded->translations->first()))->toEqualCanonicalizing($translationKeys)
        ->and($nextRequest->capturing())->toBeFalse();
});

it('rebuilds a cached render that cannot say which models it shows', function (string $entry): void {
    $listing = publicRenderDataListingThatShowsAnotherPage();
    $cache = resolve(PublicPageRenderDataCache::class);
    $key = $cache->keyForContext($listing['context']);
    expect($key)->toBeString();

    app()->instance(RenderedModelTracker::class, new NullRenderedModelTracker);

    if ($entry === 'written before render data carried model identities') {
        resolve(CapellCacheManager::class)->setToCache((string) $key, $listing['builder']());
    } else {
        $cache->remember($listing['context'], $listing['builder']);
    }

    $tracker = new RecordingRenderedModelTracker;
    app()->instance(RenderedModelTracker::class, $tracker);
    $cache->remember($listing['context'], $listing['builder']);

    $nextRequest = new RecordingRenderedModelTracker;
    app()->instance(RenderedModelTracker::class, $nextRequest);
    $cache->remember($listing['context'], $listing['builder']);

    expect($listing['calls'])->toHaveCount(2)
        ->and($tracker->keysFor($listing['embedded']))->toBe([(string) $listing['embedded']->getKey()])
        ->and($nextRequest->keysFor($listing['embedded']))->toBe([(string) $listing['embedded']->getKey()]);
})->with([
    'written before render data carried model identities',
    'written while no tracker captured model identities',
]);

it('stops capturing model identities when building render data fails', function (): void {
    $listing = publicRenderDataListingThatShowsAnotherPage();
    $tracker = new RecordingRenderedModelTracker;
    app()->instance(RenderedModelTracker::class, $tracker);

    expect(fn (): PublicPageRenderData => resolve(PublicPageRenderDataCache::class)->remember(
        $listing['context'],
        static fn (): PublicPageRenderData => throw new RuntimeException('Render failed.'),
    ))->toThrow(RuntimeException::class, 'Render failed.')
        ->and($tracker->capturing())->toBeFalse();
});

it('changes render data cache identity when public-read eligibility changes', function (): void {
    $page = Page::factory()->withTranslations()->createOne();
    $language = Language::query()->findOrFail((int) $page->translations->first()->language_id);
    $site = Site::query()->findOrFail((int) $page->site_id);
    $context = new FrontendRenderContextData($page, $site, $language, Layout::query()->find($page->layout_id), $site->theme, runtimeManifest: FrontendRuntimeManifestData::forRenderingStrategy(RenderingStrategyEnum::BladeOnly));
    $cache = resolve(PublicPageRenderDataCache::class);
    resolve(PublicPageReadEligibilityRegistry::class)->register(new class implements PublicPageReadEligibility
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        public function key(): string
        {
            return 'test-render-identity';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return true;
        }
    });
    $before = $cache->keyForContext($context);

    expect($cache->keyForContext($context))->toBe($before);

    RecordPublicReadEligibilityChangeAction::run('test');

    $after = $cache->keyForContext($context);
    expect($after)->not->toBe($before)
        ->and($cache->keyForContext($context))->toBe($after);
});
