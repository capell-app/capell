<?php

declare(strict_types=1);

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Frontend\Support\Cache\PageModelCache;
use Capell\Frontend\Support\Cache\PublicRenderDataCacheDependencyRegistry;
use Capell\Frontend\Support\Loader\PageLoader;
use Capell\Frontend\Support\Loader\SiteLoader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

// Laravel's own setting for a new application: the store gives back no objects.
beforeEach(function (): void {
    $this->folder = storage_path('framework/testing/stored-pages-' . getmypid());
    config([
        'cache.default' => 'file',
        'cache.stores.file' => ['driver' => 'file', 'path' => $this->folder],
        'cache.serializable_classes' => false,
        'capell.disable_cache' => false,
    ]);
    Cache::forgetDriver('file');
    resolve(CapellCacheManager::class)->flushLocalCache();
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
    Cache::forgetDriver('file');
});

it('reads site, domains and pages from the store on the second request', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create(['theme_id' => Theme::factory()]);
    $page = Page::factory()
        ->site($site)
        ->type(Blueprint::factory()->page()->create())
        ->published(CarbonImmutable::now())
        ->withTranslations($language, ['title' => 'Plan your visit'], slug: 'plan-your-visit')
        ->create();

    $request = static function () use ($site, $language, $page): array {
        resolve(CapellCacheManager::class)->flushLocalCache();
        DB::enableQueryLog();
        DB::flushQueryLog();

        $sites = SiteLoader::getSites();
        $loaded = SiteLoader::loadSite($sites->firstOrFail('id', $site->id), $language);
        $read = resolve(PageModelCache::class)->get(Page::class, $page->id, $loaded, $language);
        $address = PageLoader::getUrlById($page->getMorphClass(), $page->id, $loaded, $language);

        return [
            'asked' => array_column(DB::getQueryLog(), 'query'),
            'shown' => [
                $loaded?->name,
                $loaded?->theme?->name,
                $sites->firstOrFail('id', $site->id)->siteDomains->pluck('domain')->all(),
                $read?->translation?->title,
                $read?->pageUrl?->full_url,
                $address?->full_url,
            ],
        ];
    };

    $first = $request();
    $second = $request();

    expect($first['shown'])->toContain('Plan your visit')
        ->and($second['shown'])->toBe($first['shown'])
        ->and(array_values(array_filter($second['asked'], static fn (string $sql): bool => preg_match('/"(sites|site_domains|languages|pages|page_urls|translations|themes|media)"/', $sql) === 1)))->toBe([]);
});

// The first test of a process builds the database, and the setup makes a new cache manager after that.
it('clears stored pages in the cache manager everybody asks, also after the test setup made a new one', function (): void {
    resolve(PublicRenderDataCacheDependencyRegistry::class);
    $this->forgetResolvedCacheServices();
    Cache::forgetDriver('file');

    resolve(AfterSave::class)->once('clear', static function (): void {
        resolve(PublicRenderDataCacheDependencyRegistry::class)->invalidateMany([], static function (): void {
            resolve(CapellCacheManager::class)->removeCacheKey('page-one');
        });
    });

    $built = 0;
    $request = static function () use (&$built): void {
        resolve(CapellCacheManager::class)->flushLocalCache();
        resolve(CapellCacheManager::class)->rememberCache('page-one', static function () use (&$built): string {
            $built++;

            return 'Plan your visit';
        });
    };

    $request();
    $request();

    expect($built)->toBe(1);
});
