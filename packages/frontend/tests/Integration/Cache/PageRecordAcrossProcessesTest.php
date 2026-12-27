<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\Frontend\Support\Cache\PageModelCache;
use Carbon\CarbonImmutable;

/** A process that has not saved anything yet: what the cache manager learned in another one is not there. */
function anotherCacheProcess(): void
{
    app()->forgetInstance(CapellCacheManager::class);
    app()->forgetInstance(CacheInvalidationRegistry::class);
}

it('shows new words at once in a process that only reads', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->createOne();
    $page = Page::factory()
        ->site($site)
        ->published(CarbonImmutable::parse('2020-01-01'))
        ->withTranslations($language, ['title' => 'First words'], slug: 'read-by-another-process')
        ->createOne();

    $title = static fn (): ?string => resolve(PageModelCache::class)->get(Page::class, $page->id, $site, $language)?->translation?->title;

    anotherCacheProcess();
    expect($title())->toBe('First words');

    anotherCacheProcess();
    // Building the registry is what a save does before it clears.
    resolve(CacheInvalidationRegistry::class);
    $page->translations()->where('language_id', $language->getKey())->firstOrFail()->forceFill(['title' => 'New words'])->save();

    anotherCacheProcess();
    expect($title())->toBe('New words');
});

it('finds a stored record by the same key whether or not its process has saved anything', function (string $key): void {
    anotherCacheProcess();
    resolve(CapellCacheManager::class)->setToCache($key, 'stored by a visit');

    anotherCacheProcess();
    resolve(CacheInvalidationRegistry::class);

    expect(resolve(CapellCacheManager::class)->getFromCache($key))->toBe('stored by a visit');
})->with(['page-1', 'site-1', 'site-related-1', 'homepage-1', 'system-page-1', 'navigation-1', 'site-navigations-1']);
