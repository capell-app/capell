<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Support\Loader\SiteLoader;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Loads the page that an editor chose as the main version of this one, with all that the head of the page reads of it.
 * It is read again each time, because this page can be stored for longer than the chosen page stays open. The chosen
 * page is declared as read, so that a stored copy of this page is renewed when the chosen page changes.
 *
 * @method static void run(Pageable $page, Site $site)
 */
final class LoadCanonicalPageAction
{
    use AsFake;
    use AsObject;

    public function handle(Pageable $page, Site $site): void
    {
        if (! $page instanceof Page || data_get($page->meta, 'canonical_pageable_id') === null) {
            return;
        }

        $page->load(['canonicalPage.pageUrls', 'canonicalPage.blueprint', 'canonicalPage.translations']);
        $chosen = $page->canonicalPage;

        if (! $chosen instanceof Page) {
            return;
        }

        $site->loadMissing('siteDomains');
        $languages = SiteLoader::languages();

        $chosen->pageUrls->each(static function (PageUrl $pageUrl) use ($languages, $site): void {
            $pageUrl->setRelation('language', $languages->firstWhere('id', $pageUrl->language_id));
            $pageUrl->setRelation('siteDomain', $site->siteDomains->first(
                static fn (SiteDomain $domain): bool => $domain->status && $domain->language_id === $pageUrl->language_id,
            ));
        });

        resolve(RenderedModelTracker::class)->track($chosen);
    }
}
