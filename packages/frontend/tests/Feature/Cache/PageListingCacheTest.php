<?php

declare(strict_types=1);

use Capell\Core\Enums\PageOrderEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Frontend\Data\PageListingRequestData;
use Capell\Frontend\Data\PageListingSpec;
use Capell\Frontend\Enums\CacheEnum;
use Capell\Frontend\Support\Cache\PageListingCache;

it('produces the same cache key regardless of pagination page', function (): void {
    $language = new Language()->forceFill(['id' => 1]);
    $site = new Site()->forceFill(['id' => 2]);
    $keyOfPage = static fn (int $paginationPage): string => PageListingSpec::fromRequest(
        new PageListingRequestData(language: $language, site: $site, limit: 10, paginationPage: $paginationPage, ordering: PageOrderEnum::Latest, withPagination: true),
    )->toCacheKey();

    expect($keyOfPage(3))->toBe($keyOfPage(1));
});

it('produces different keys for different filter parameters', function (): void {
    $base = new PageListingSpec(1, 2, null, null, null, null, null, null, null, null, false, true, null, '');
    $withType = new PageListingSpec(1, 2, 'children', null, null, null, null, null, null, null, false, true, null, '');

    expect($base->toCacheKey())->not->toBe($withType->toCacheKey());
});

it('keeps the page ids of each generation apart', function (): void {
    expect(CacheEnum::pageIds('page-ids-1-2-limit-10', generation: 3))
        ->not->toBe(CacheEnum::pageIds('page-ids-1-2-limit-10', generation: 4))
        ->not->toBe(CacheEnum::pageIds('page-ids-1-2-limit-20', generation: 3));
});

it('keeps each page model apart by type, id, site and language', function (): void {
    $keys = [
        CacheEnum::pageModel('App\\Models\\Article', 42, siteId: 1, languageId: 2),
        CacheEnum::pageModel('App\\Models\\Event', 42, siteId: 1, languageId: 2),
        CacheEnum::pageModel('App\\Models\\Article', 43, siteId: 1, languageId: 2),
        CacheEnum::pageModel('App\\Models\\Article', 42, siteId: 3, languageId: 2),
        CacheEnum::pageModel('App\\Models\\Article', 42, siteId: 1, languageId: 3),
    ];

    expect(array_unique($keys))->toBe($keys);
});

it('counts the listing generation of each site and language apart', function (): void {
    $keys = [
        CacheEnum::listingGeneration(siteId: 1, languageId: 2),
        CacheEnum::listingGeneration(siteId: 1, languageId: 3),
        CacheEnum::listingGeneration(siteId: 2, languageId: 2),
    ];

    expect(array_unique($keys))->toBe($keys);
});

it('stores and returns an ordered int array from the listing cache', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    $type = Blueprint::factory()->page()->create();

    $first = Page::factory()->site($site)->type($type)->withTranslations($language, [], slug: 'a')->create();
    $second = Page::factory()->site($site)->type($type)->withTranslations($language, [], slug: 'b')->create();

    $spec = new PageListingSpec(
        languageId: $language->id,
        siteId: $site->id,
        type: null,
        ordering: null,
        pageType: null,
        pageGroup: null,
        typeKey: null,
        morphModel: null,
        pageableId: null,
        pageableType: null,
        optionalLanguage: false,
        onlyListableTypes: true,
        limit: null,
        cacheKeySuffix: '',
    );

    $cache = resolve(PageListingCache::class);

    $latestFirst = fn (): array => Page::query()->whereBelongsTo($site)->orderByDesc('id')->pluck('id')->all();

    expect($cache->getIds($spec, $latestFirst))->toBe([$second->id, $first->id])
        // Read back from the store, in the same order.
        ->and($cache->getIds($spec, static fn (): array => []))->toBe([$second->id, $first->id]);
});

it('returns cached ids on second call without executing the loader', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create();

    $spec = new PageListingSpec($language->id, $site->id, null, null, null, null, null, null, null, null, false, true, null, '');
    $cache = resolve(PageListingCache::class);

    $callCount = 0;
    $loader = function () use (&$callCount): array {
        $callCount++;

        return [1, 2, 3];
    };

    $cache->getIds($spec, $loader);
    $cache->getIds($spec, $loader);

    expect($callCount)->toBe(1);
});

it('invalidates listing entries by incrementing the generation counter', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create();

    $spec = new PageListingSpec($language->id, $site->id, null, null, null, null, null, null, null, null, false, true, null, '');
    $cache = resolve(PageListingCache::class);

    $callCount = 0;
    $loader = function () use (&$callCount): array {
        $callCount++;

        return [10, 20];
    };

    $cache->getIds($spec, $loader);
    $cache->invalidateListings($site->id, $language->id);
    $cache->getIds($spec, $loader);

    expect($callCount)->toBe(2);
});
