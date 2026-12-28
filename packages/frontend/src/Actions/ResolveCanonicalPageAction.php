<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\PublicRead\PageUrlIsPubliclyReadableAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Renderables\PageKinds;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The page that an editor chose as the main version of this one, while search engines can be sent there. It is null
 * when nothing is chosen, and when the chosen page is closed, is kept from search engines, belongs to another site, has
 * no address or words in this language or names another page as its own main version. The page then stands for itself.
 *
 * It reads the relations that were loaded with the page, so a page without them has no chosen page.
 *
 * @method static Page|null run(Pageable $page, Language $language)
 */
final class ResolveCanonicalPageAction
{
    use AsFake;
    use AsObject;

    public function handle(Pageable $page, Language $language): ?Page
    {
        if (! $page instanceof Page || ! $page->relationLoaded('canonicalPage')) {
            return null;
        }

        $chosen = $page->canonicalPage;

        if (! $chosen instanceof Page
            || ! $chosen->relationLoaded('pageUrls')
            || $chosen->is($page)
            || $chosen->site_id !== $page->site_id) {
            return null;
        }

        $address = $chosen->pageUrls
            ->where('language_id', $language->id)
            ->whereNull('type')
            ->where('status', true)
            ->sortBy('id')
            ->first();

        return $address instanceof PageUrl
            && $address->relationLoaded('siteDomain')
            && $address->getRelation('siteDomain') instanceof SiteDomain
            && ! $this->pointsElsewhere($chosen, $address)
            && $this->isForSearchEngines($chosen, $language)
            && $this->isOpen($chosen, $address)
                ? $chosen
                : null;
    }

    /** Search engines do not follow a chain: the page named as the main version has to name itself. */
    private function pointsElsewhere(Page $page, PageUrl $address): bool
    {
        $configuredUrl = data_get($page->meta, 'canonical_url');

        if (is_string($configuredUrl) && trim($configuredUrl) !== '') {
            return rtrim(trim($configuredUrl), '/') !== rtrim((string) $address->full_url, '/');
        }

        $chosenId = data_get($page->meta, 'canonical_pageable_id');

        return $chosenId !== null
            && ((string) $chosenId !== (string) $page->getKey()
                || data_get($page->meta, 'canonical_pageable_type') !== $page->getMorphClass());
    }

    /** A page named as the main version takes the copy out of the results too when it is itself kept out of them. */
    private function isForSearchEngines(Page $page, Language $language): bool
    {
        // Without words of its own in this language the page is shown in another one, and is kept out for that.
        if ($page->relationLoaded('translations') && $page->translations->doesntContain('language_id', $language->id)) {
            return false;
        }

        return array_intersect(['noindex', 'none'], ResolvePageRobotsDirectivesAction::run($page, $language)) === [];
    }

    /** Whether visitors can open the page, so that search engines are sent to an address that answers. */
    private function isOpen(Page $page, PageUrl $address): bool
    {
        // A caller may have loaded only the addresses of the page.
        $blueprint = $page->loadMissing('blueprint')->blueprint;

        return $page->publishVisibilityState() === PublishVisibilityStateEnum::published
            && $blueprint instanceof Blueprint
            && $blueprint->status
            && data_get($blueprint->meta, 'accessible') !== false
            && resolve(PageKinds::class)->missingComponent($page) === null
            && PageUrlIsPubliclyReadableAction::run($address);
    }
}
