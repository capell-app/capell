<?php

declare(strict_types=1);

use Capell\Core\Enums\CacheTime;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Frontend\Actions\GenerateAllMaintenancePageCachesAction;
use Capell\Frontend\Actions\PurgeCdnCacheByPageAction;
use Capell\Frontend\Actions\RenderPlainMaintenancePageAction;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Contracts\StaticMaintenancePageStore;
use Capell\Frontend\Data\FrontendRenderPayload;
use Capell\Frontend\Enums\CacheEnum;
use Capell\Frontend\Http\Middleware\PreventAuthenticatedFrontendRenderingWhenHtmlCacheable;
use Capell\Frontend\Jobs\FlushCdnPurgeBatchJob;
use Capell\Frontend\Support\Cache\CacheInvalidationDependencyRegistry;
use Capell\Frontend\Support\Cache\FragmentCache;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Frontend\Tests\Support\FencesTestArtefactStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

it('keeps cached things of another record, site or language under another key', function (): void {
    $keysFor = static fn (string $type, int $id, int $site, int $language): array => [
        'site' => CacheEnum::site($site, $language),
        'siteMedia' => CacheEnum::siteMedia($site, $language),
        'sitePage' => CacheEnum::sitePage($type, $site, $language),
        'pageLanguages' => CacheEnum::pageLanguages($type, $id, $language),
        'siteRelated' => CacheEnum::siteRelated($site, $language),
        'pageCanonicals' => CacheEnum::pageCanonicals($type, $id, $language),
        'systemPage' => CacheEnum::systemPage($type, $site, $language),
        'homePage' => CacheEnum::homePage($site, $language),
        'pageNext' => CacheEnum::pageNext($type, $id, $site, $language),
        'pagePrevious' => CacheEnum::pagePrevious($type, $id, $site, $language),
        'pageAncestors' => CacheEnum::pageAncestors($id, $site, $language),
        'pageByUrl' => CacheEnum::pageByUrl('about', $site, $language, $type, $id),
        'publicRenderData' => CacheEnum::publicRenderData($type, $id, $site, $language, 'blade', 'v1'),
        'publicRenderDataGeneration' => CacheEnum::publicRenderDataGeneration($type, $id, $site, $language),
        'urlById' => CacheEnum::urlById($type, $id, $site, $language),
        'loadPage' => CacheEnum::loadPage($type, $id, $site, $language),
        'navigation' => CacheEnum::navigation($type, $site, $language),
        'pageModel' => CacheEnum::pageModel($type, $id, $site, $language),
        'listingGeneration' => CacheEnum::listingGeneration($site, $language),
        'pages' => CacheEnum::pages($language, $site, 12, ['pageable_type' => $type, 'pageable_id' => $id]),
    ];

    $first = $keysFor('post', 99, 10, 2);
    $ofOnePage = ['pageLanguages', 'pageCanonicals', 'pageNext', 'pagePrevious', 'pageByUrl', 'publicRenderData', 'publicRenderDataGeneration', 'urlById', 'loadPage', 'pageModel', 'pages'];
    $shared = static fn (array $other): array => array_keys(array_intersect_assoc($first, $other));

    expect(array_unique($first))->toHaveCount(count($first))
        ->and($keysFor('post', 99, 10, 2))->toBe($first)
        ->and($shared($keysFor('post', 99, 10, 3)))->toBe([])
        // A page belongs to one site, so its languages and canonicals need no site.
        ->and(array_diff($shared($keysFor('post', 99, 11, 2)), ['pageLanguages', 'pageCanonicals']))->toBe([])
        // Ids are only unique within one type of page.
        ->and(array_intersect($shared($keysFor('event', 99, 10, 2)), $ofOnePage))->toBe([])
        ->and(array_intersect($shared($keysFor('post', 98, 10, 2)), [...$ofOnePage, 'pageAncestors']))->toBe([])
        ->and(CacheEnum::pageError(10, 2))->toBe(CacheEnum::systemPage('error', 10, 2))
        ->and(CacheEnum::custom('hero', 'site'))->not->toBe(CacheEnum::custom('hero'))
        ->and(CacheEnum::navigation('main', 10))->not->toBe(CacheEnum::navigation('main', 10, 2))
        ->and(CacheEnum::siteNavigations(10))->not->toBe(CacheEnum::siteNavigations(11))
        ->and(CacheEnum::navigationById(5))->not->toBe(CacheEnum::navigationById(6))
        ->and(CacheEnum::media(7))->not->toBe(CacheEnum::media(8))
        ->and(CacheEnum::pageIds('listing-key', 4))->not->toBe(CacheEnum::pageIds('listing-key', 5));
});

it('gives a page listing its own key for every option that changes what it lists', function (): void {
    $options = [
        ['pageable_type' => 'article', 'pageable_id' => 55],
        ['pageable_type' => 'article', 'pageable_id' => 56],
        ['type' => 'news'],
        ['with_image' => true],
        ['with_parent' => true],
        ['with_date' => true],
        ['with_child_count' => true],
        ['with_children' => true],
        ['only_listable_types' => '1'],
        ['page_type' => 'post'],
        ['page_group' => 'marketing'],
        ['type_key' => 'case-study'],
        ['ordering' => 'latest'],
        ['with_pagination' => true, 'pagination_key' => 'p', 'pagination_page' => 3],
        ['with_pagination' => true, 'pagination_key' => 'p', 'pagination_page' => 4],
        ['cache_key_prepend' => 'homepage'],
        [],
    ];
    $keys = array_map(static fn (array $listing): string => CacheEnum::pages(2, 10, 12, $listing), $options);

    expect(array_unique($keys))->toHaveCount(count($options))
        ->and($keys)->not->toContain(CacheEnum::pages(3, 10, 12))
        ->and($keys)->not->toContain(CacheEnum::pages(2, 11, 12))
        ->and($keys)->not->toContain(CacheEnum::pages(2, 10, 13));
});

it('reaches every cached page, site and home entry when a language changes', function (string $key): void {
    $patterns = resolve(CacheInvalidationDependencyRegistry::class)->patternsFor(Language::class);

    expect(Str::is($patterns, $key))->toBeTrue();
})->with([
    'site' => fn (): string => CacheEnum::site(10, 2),
    'site media' => fn (): string => CacheEnum::siteMedia(10, 2),
    'site page' => fn (): string => CacheEnum::sitePage('children', 10, 2),
    'related sites' => fn (): string => CacheEnum::siteRelated(10, 2),
    'page languages' => fn (): string => CacheEnum::pageLanguages('page', 99, 2),
    'canonicals' => fn (): string => CacheEnum::pageCanonicals('page', 99, 2),
    'error page' => fn (): string => CacheEnum::pageError(10, 2),
    'home page' => fn (): string => CacheEnum::homePage(10, 2),
    'next page' => fn (): string => CacheEnum::pageNext('page', 99, 10, 2),
    'previous page' => fn (): string => CacheEnum::pagePrevious('page', 99, 10, 2),
    'ancestors' => fn (): string => CacheEnum::pageAncestors(99, 10, 2),
    'page by address' => fn (): string => CacheEnum::pageByUrl('about', 10, 2, 'page', 99),
    'address by page' => fn (): string => CacheEnum::urlById('page', 99, 10, 2),
    'page relations' => fn (): string => CacheEnum::loadPage('parent', 99, 10, 2),
    'page record' => fn (): string => CacheEnum::pageModel(Page::class, 99, 10, 2),
]);

it('lets packages compose frontend route middleware without duplicates', function (): void {
    $registry = new FrontendRouteMiddlewareRegistry;

    $registry
        ->prepend(['tenant.context', 'web'])
        ->append(['frontend.metrics', 'web'])
        ->insertBefore('frontend.resolve', ['theme.preview', 'tenant.context'])
        ->insertAfter('frontend.resolve', ['frontend.assets', 'frontend.metrics'])
        ->insertBefore('missing.middleware', ['fallback.before'])
        ->insertAfter('also.missing', ['fallback.after']);

    $middleware = $registry->all();
    $lastMiddlewareKey = array_key_last($middleware);
    assert(is_int($lastMiddlewareKey));

    expect($middleware[0])->toBe('fallback.before')
        ->and($middleware)->toContain('tenant.context')
        ->and(array_count_values($middleware)['web'])->toBe(1)
        ->and(array_count_values($middleware)['tenant.context'])->toBe(1)
        ->and(array_search('theme.preview', $middleware, true))->toBeLessThan(array_search('frontend.resolve', $middleware, true))
        ->and(array_search('frontend.assets', $middleware, true))->toBeGreaterThan(array_search('frontend.resolve', $middleware, true))
        ->and($middleware[$lastMiddlewareKey])->toBe('fallback.after');
});

it('fails the static HTML generator when selected URL filters do not match eligible pages', function (): void {
    expect(Artisan::call('capell:generate-html', [
        '--site' => 'not-numeric',
        '--url' => ['/missing-page', 42, '/also-missing'],
    ]))->toBe(1)
        ->and(Artisan::output())->toContain(
            'generate static Capell HTML',
            '/missing-page',
            '/also-missing',
        )
        ->not->toContain('Generated ');
});

it('purges CDN and fragment caches for page surrogate keys', function (): void {
    config(['capell-frontend.cdn_provider' => 'fastly']);

    Bus::fake([FlushCdnPurgeBatchJob::class]);

    $language = Language::factory()->english()->createOne();
    $theme = Theme::factory()->createOne(['default' => true]);
    $site = Site::factory()->withTranslations($language)->theme($theme)->createOne([
        'language_id' => $language->getKey(),
    ]);
    $layout = Layout::factory()->site($site)->createOne(['default' => true]);
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Cached page'])
        ->createOne();

    resolve(FragmentCache::class)->remember(
        'page-fragment',
        static fn (): string => 'cached fragment',
        surrogateKeys: ['page-' . $page->getKey(), 'site-' . $site->getKey(), 'lang-' . $language->code],
    );

    expect(resolve(FragmentCache::class)->remember('page-fragment', static fn (): string => 'regenerated'))->toBe('cached fragment');

    PurgeCdnCacheByPageAction::run($page);

    expect(resolve(FragmentCache::class)->remember('page-fragment', static fn (): string => 'regenerated'))->toBe('regenerated');

    Bus::assertDispatched(FlushCdnPurgeBatchJob::class, fn (FlushCdnPurgeBatchJob $job): bool => $job->queue === config('capell-frontend.purge_queue', 'default'));
});

it('skips CDN purge jobs without skipping fragment invalidation when no provider is configured', function (): void {
    config(['capell-frontend.cdn_provider' => null]);

    Bus::fake([FlushCdnPurgeBatchJob::class]);

    $language = Language::factory()->english()->createOne();
    $theme = Theme::factory()->createOne(['default' => true]);
    $site = Site::factory()->withTranslations($language)->theme($theme)->createOne([
        'language_id' => $language->getKey(),
    ]);
    $layout = Layout::factory()->site($site)->createOne(['default' => true]);
    $page = Page::factory()
        ->site($site)
        ->layout($layout)
        ->withTranslations($language, ['title' => 'Cached page'])
        ->createOne();

    resolve(FragmentCache::class)->remember(
        'page-fragment',
        static fn (): string => 'cached fragment',
        surrogateKeys: ['page-' . $page->getKey(), 'site-' . $site->getKey(), 'lang-' . $language->code],
    );

    expect(resolve(FragmentCache::class)->remember('page-fragment', static fn (): string => 'regenerated'))->toBe('cached fragment');

    PurgeCdnCacheByPageAction::run($page);

    expect(resolve(FragmentCache::class)->remember('page-fragment', static fn (): string => 'regenerated'))->toBe('regenerated');

    Bus::assertNotDispatched(FlushCdnPurgeBatchJob::class);
});

it('generates maintenance caches only for enabled sites in display order', function (): void {
    $store = new class implements StaticMaintenancePageStore
    {
        use FencesTestArtefactStore;

        /** @var array<string, string> */
        public array $files = [];

        public function exists(string $file): bool
        {
            return array_key_exists($file, $this->files);
        }

        public function path(string $file): ?string
        {
            return $this->exists($file) ? storage_path('framework/testing/' . str_replace('/', '-', $file)) : null;
        }

        public function put(PublicArtefactPermit $permit, string $file, string $contents): void
        {
            $this->files[$file] = $contents;
        }
    };
    app()->instance(StaticMaintenancePageStore::class, $store);
    RenderPlainMaintenancePageAction::shouldRun()
        ->andReturnUsing(fn (Site $site): string => '<h1>Maintenance for ' . e($site->name) . '</h1>');

    $english = Language::factory()->english()->createOne();
    $theme = Theme::factory()->createOne(['default' => true]);
    $firstSite = Site::factory()
        ->withTranslations($english)
        ->theme($theme)
        ->createOne(['language_id' => $english->getKey(), 'name' => 'Alpha', 'status' => true]);
    $secondSite = Site::factory()
        ->withTranslations($english)
        ->theme($theme)
        ->createOne(['language_id' => $english->getKey(), 'name' => 'Beta', 'status' => true]);
    Site::factory()
        ->withTranslations($english)
        ->theme($theme)
        ->createOne(['language_id' => $english->getKey(), 'name' => 'Draft', 'status' => false]);

    $total = GenerateAllMaintenancePageCachesAction::run();

    expect($total)->toBe(2)
        ->and($store->files)->toHaveCount(2)
        ->and(implode("\n", $store->files))->toContain($firstSite->name)
        ->and(implode("\n", $store->files))->toContain($secondSite->name);
});

it('renders cacheable frontend GET requests anonymously even when Laravel has a user resolver', function (): void {
    config()->set('capell-frontend.html_cache', true);

    $language = Language::factory()->english()->createOne();
    $site = Site::factory()->withTranslations($language)->createOne(['language_id' => $language->getKey()]);
    $type = Blueprint::factory()->page()->meta(['cache_time' => CacheTime::Daily->value])->createOne();
    $page = Page::factory()
        ->site($site)
        ->type($type)
        ->published()
        ->withTranslations($language, ['title' => 'Cacheable'])
        ->createOne()
        ->fresh(['blueprint']);
    expect($page)->toBeInstanceOf(Page::class);

    $reader = new class($page) implements FrontendContextReader
    {
        /** @var array<string, mixed> */
        private array $data = [];

        public function __construct(private readonly Page $page) {}

        public function site(): ?Site
        {
            return null;
        }

        public function language(): ?Language
        {
            return null;
        }

        public function page(): Page
        {
            return $this->page;
        }

        public function layout(): ?Layout
        {
            return null;
        }

        public function theme(): ?Theme
        {
            return null;
        }

        public function params(): array
        {
            return [];
        }

        public function slug(): ?string
        {
            return null;
        }

        public function isError(): bool
        {
            return false;
        }

        public function setFrontendData(string $key, mixed $value): self
        {
            $this->data[$key] = $value;

            return $this;
        }

        public function getFrontendData(?string $key = null): mixed
        {
            return $key === null ? $this->data : ($this->data[$key] ?? null);
        }

        public function renderPayload(): FrontendRenderPayload
        {
            return FrontendRenderPayload::fromBag($this->data);
        }
    };
    app()->instance(FrontendContextReader::class, $reader);

    $request = Request::create('/cacheable', Symfony\Component\HttpFoundation\Request::METHOD_GET);
    $request->setUserResolver(fn (): object => (object) ['id' => 1]);

    $response = resolve(PreventAuthenticatedFrontendRenderingWhenHtmlCacheable::class)->handle(
        $request,
        function (Request $request): Response {
            expect($request->user())->toBeNull();

            return new Response('public html');
        },
    );

    expect($response->getContent())->toBe('public html');
});
