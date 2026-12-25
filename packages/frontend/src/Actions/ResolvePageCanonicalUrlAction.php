<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\PublicRead\PageUrlIsPubliclyReadableAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\TranslationResolutionData;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Renderables\PageKinds;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static string|null run(Pageable $page, Language $language)
 */
final class ResolvePageCanonicalUrlAction
{
    use AsFake;
    use AsObject;

    public function handle(Pageable $page, Language $language): ?string
    {
        $configuredUrl = data_get($page->meta ?? [], 'canonical_url');

        if (is_string($configuredUrl) && trim($configuredUrl) !== '') {
            return trim($configuredUrl);
        }

        if ($page instanceof Page && $page->relationLoaded('canonicalPage') && $page->canonicalPage instanceof Page && $page->canonicalPage->relationLoaded('pageUrls')) {
            $canonicalPageUrl = $this->canonicalPageUrl($page->canonicalPage, $language->id);

            if ($canonicalPageUrl?->full_url !== null && $this->isOpen($page->canonicalPage, $canonicalPageUrl)) {
                return $canonicalPageUrl->full_url;
            }
        }

        // A page served from a fallback language is canonical at the served language's URL.
        $resolution = TranslationResolutionData::forLoaded($page, $language);

        if ($resolution?->isFallback() === true && $page instanceof Page && $page->relationLoaded('pageUrls')) {
            $servedPageUrl = $this->canonicalPageUrl($page, $resolution->servedLanguageId);

            if ($servedPageUrl?->full_url !== null) {
                return $servedPageUrl->full_url;
            }
        }

        $pageUrl = $page->relationLoaded('pageUrl') ? $page->pageUrl : null;

        if ($page instanceof Page && $pageUrl?->type === UrlTypeEnum::Alias && $page->relationLoaded('pageUrls')) {
            $canonicalPageUrl = $this->canonicalPageUrl($page, $language->id);

            if ($canonicalPageUrl?->full_url !== null) {
                return $canonicalPageUrl->full_url;
            }
        }

        return $pageUrl instanceof PageUrl && $pageUrl->type === null && $pageUrl->status
            ? $pageUrl->full_url
            : null;
    }

    /** Whether visitors can open the page that an editor chose, so that search engines are sent to an address that answers. */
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

    private function canonicalPageUrl(Page $page, int $languageId): ?PageUrl
    {
        return $page->pageUrls
            ->where('language_id', $languageId)
            ->whereNull('type')
            ->where('status', true)
            ->sortBy('id')
            ->first();
    }
}
