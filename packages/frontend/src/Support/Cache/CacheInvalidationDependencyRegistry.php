<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Cache\CacheDependencyRegistry;
use Capell\Core\Support\Media\MediaModel;

/**
 * Frontend's built-in cache dependencies for Core models, combined with the
 * dependencies packages declare through Core's {@see CacheDependencyRegistry}.
 */
final class CacheInvalidationDependencyRegistry
{
    /** The Navigation package's menu, which Core never loads itself. */
    private const string NAVIGATION = 'Capell\Navigation\Models\Navigation';

    /** @var array<class-string|string, list<string>> */
    private const array BUILT_IN_DEPENDENCIES = [
        // Site-level data is rendered into every page — the site name reaches the
        // page title through the meta separator, and the site's theme and settings
        // shape the whole document. Without page-* a site rename leaves every
        // cached page showing the old one, which is why Language already lists it.
        Site::class => ['sites', 'site-*', 'site-related-*', 'page-*'],
        // A language's fallback chain decides which translation, system page and home
        // page every language renders, so a language change reaches all of them.
        Language::class => ['languages', 'page-*', 'site-*', 'system-page-*', 'homepage-*'],
        // A page is cached with its layout, which says whether the page's text is hidden, and
        // other pages are cached with it as their next or previous page.
        Layout::class => ['page-*'],
        // Class-wide plans (invalidateForModel(Page::class), e.g. after a SiteSpec privacy
        // repair or a query-level change) retire every system page with the rest. A single
        // page save does not use these patterns: PageCacheInvalidator::planForPage forgets
        // that page's exact system-page and home-page keys instead.
        Page::class => ['pages', 'page-*', 'homepage-*', 'page-error-*', 'system-page-*'],
        self::NAVIGATION => ['navigation-*', 'site-navigations-*'],
        // Generated URLs embed the domain when use_site_domain_for_urls is on, so a
        // domain change leaves stale absolute URLs baked into cached pages.
        SiteDomain::class => ['sites', 'site-*', 'page-*'],
        // Both are kept inside the cached site and the cached page, home and system pages included.
        Theme::class => ['site-*', 'page-*', 'homepage-*', 'system-page-*'],
        Blueprint::class => ['site-*', 'page-*', 'homepage-*', 'system-page-*'],
    ];

    /**
     * A picture from the library of a package belongs to no page, so nothing says which cached pages it is kept
     * inside. All of them are built again when it changes, as for a theme.
     */
    private const array LIBRARY_PICTURE_DEPENDENCIES = ['site-*', 'page-*', 'homepage-*', 'system-page-*'];

    public function __construct(
        private readonly CacheDependencyRegistry $declarations,
    ) {}

    /** @return list<string> */
    public static function builtInPatterns(): array
    {
        return array_values(array_unique(array_merge(...array_values(self::BUILT_IN_DEPENDENCIES))));
    }

    public static function isNavigation(string $modelClass): bool
    {
        return $modelClass === self::NAVIGATION;
    }

    /** @param string|array<string> $cachePatterns */
    public function register(string $modelClass, string|array $cachePatterns): void
    {
        $this->declarations->declare($modelClass, $cachePatterns);
    }

    /** @return list<string> */
    public function patternsFor(string $modelClass): array
    {
        return array_values(array_unique([
            ...self::BUILT_IN_DEPENDENCIES[$modelClass] ?? [],
            ...$this->isLibraryPicture($modelClass) ? self::LIBRARY_PICTURE_DEPENDENCIES : [],
            ...$this->declarations->patternsFor($modelClass),
        ]));
    }

    /** @return list<string> */
    public function allPatterns(): array
    {
        return array_values(array_unique(array_merge(
            ...array_values(self::BUILT_IN_DEPENDENCIES),
            ...array_values($this->declarations->all()),
        )));
    }

    /** Core's own uploads are found by the page they belong to. */
    private function isLibraryPicture(string $modelClass): bool
    {
        return $modelClass === MediaModel::class() && ! is_a($modelClass, Media::class, true);
    }
}
