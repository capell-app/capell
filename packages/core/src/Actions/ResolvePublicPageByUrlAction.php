<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Actions\PublicRead\ResolvePublicPageTextAction;
use Capell\Core\Actions\Translations\HydratePageLanguagesAction;
use Capell\Core\Actions\Translations\ResolveLanguageFallbackChainAction;
use Capell\Core\Actions\Translations\ResolveTranslationAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\PublicPageFieldsData;
use Capell\Core\Data\PublicPageResolutionData;
use Capell\Core\Data\TranslationResolutionData;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Url\PageUrlSpelling;
use Capell\Core\Support\Url\UrlPathNormalizer;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static PublicPageResolutionData run(Site $site, Language $language, string $url, ?int $revisionPageId = null, ?PageUrl $resolvedPageUrl = null)
 */
class ResolvePublicPageByUrlAction
{
    use AsFake;
    use AsObject;

    public function handle(
        Site $site,
        Language $language,
        string $url,
        ?int $revisionPageId = null,
        ?PageUrl $resolvedPageUrl = null,
    ): PublicPageResolutionData {
        $normalizedUrl = $this->normalizeUrl($url);

        $translatedUrl = null;

        $pageUrl = $this->usableResolvedPageUrl($resolvedPageUrl, $site, $language, $normalizedUrl)
            ?? $this->resolvePageUrl($site, $language, $normalizedUrl)
            ?? $this->resolveFallbackPageUrl($site, $language, $normalizedUrl, $translatedUrl);

        if (! $pageUrl instanceof PageUrl) {
            $this->logResolutionFailure($site, $normalizedUrl, 'no_matching_page_url');

            return $this->missing($site, $language, $translatedUrl);
        }

        $page = $this->resolvePage($pageUrl, $site, $language, $revisionPageId);

        if (! $page instanceof Pageable) {
            // The URL matched a PageUrl row but the page itself was filtered out by
            // applyPublicPageConstraints (page-type enabled/accessible, published date,
            // morph map) or failed revision validation. This is the gate that hid the
            // homepage 404 on MySQL, so it gets its own reason.
            $this->logResolutionFailure($site, $normalizedUrl, 'page_not_resolvable');

            return $this->missing($site, $language);
        }

        // The requested language first, then its configured fallback chain. No
        // translation on the chain is a 404: fallback is opt-in per language.
        $resolution = ResolveTranslationAction::run($page, $language);

        if (! $resolution instanceof TranslationResolutionData) {
            $this->logResolutionFailure($site, $normalizedUrl, 'no_translation');

            return $this->missing($site, $language);
        }

        // `translations.language` is eager-loaded, so fallback content carries its own
        // language whether or not that language has a URL for this page.
        $translation = $resolution->translation;
        $page->setRelation('translation', $translation);

        return new PublicPageResolutionData(
            page: $page,
            site: $site,
            language: $language,
            layout: $page->layout,
            fields: new PublicPageFieldsData(
                url: $normalizedUrl,
                title: $translation->title,
                content: ResolvePublicPageTextAction::run($page, $translation)->content,
                meta: (array) $translation->meta,
            ),
            translation: $resolution,
        );
    }

    private function normalizeUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '' || $url === '/') {
            return '/';
        }

        return UrlPathNormalizer::canonicalEncoding('/' . trim($url, '/'));
    }

    private function resolvePageUrl(Site $site, Language|int $language, string $url): ?PageUrl
    {
        $languageId = $language instanceof Language ? $language->getKey() : $language;

        $publicPageableMorphTypes = ResolvePublicPageableMorphTypesAction::run();

        if ($publicPageableMorphTypes === []) {
            return null;
        }

        return PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $languageId)
            ->where('url', $url)
            ->enabled()
            ->where(function (Builder $query): void {
                $query
                    ->whereNull('type')
                    ->orWhere('type', '!=', UrlTypeEnum::Redirect);
            })
            ->whereIn('pageable_type', $publicPageableMorphTypes)
            ->whereHasMorph(
                'pageable',
                $publicPageableMorphTypes,
                fn (BuilderContract $pageableQuery): BuilderContract => $this->applyPublicPageConstraints($pageableQuery, $site),
            )
            ->first();
    }

    /**
     * A language with a configured fallback answers the fallback language's URL for a
     * page that has no translation of its own in the requested language, so a visitor
     * on the French domain still reaches an English-only page. A page that does have a
     * translation in the requested language is only served at that translation's URL.
     */
    private function resolveFallbackPageUrl(Site $site, Language $language, string $url, ?PageUrl &$translatedUrl = null): ?PageUrl
    {
        foreach (array_slice(ResolveLanguageFallbackChainAction::run($language), 1) as $fallbackLanguageId) {
            $pageUrl = $this->resolvePageUrl($site, $fallbackLanguageId, $url);

            if (! $pageUrl instanceof PageUrl) {
                continue;
            }

            $hasOwnTranslation = Translation::query()
                ->where('translatable_type', $pageUrl->pageable_type)
                ->where('translatable_id', $pageUrl->pageable_id)
                ->where('language_id', $language->getKey())
                ->exists();

            // That page is served at its own requested-language URL, not this one; a later
            // language in the chain may still map this path to an untranslated page.
            if ($hasOwnTranslation) {
                $translatedUrl ??= $this->ownLanguageUrl($pageUrl, $site, $language, $url);

                continue;
            }

            return $pageUrl;
        }

        return null;
    }

    /**
     * The page's own enabled URL in the requested language, for a path that now has a real
     * translation: the old fallback path leads there instead of answering not found.
     */
    private function ownLanguageUrl(PageUrl $fallbackUrl, Site $site, Language $language, string $requestedUrl): ?PageUrl
    {
        $ownUrl = PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->where('pageable_type', $fallbackUrl->pageable_type)
            ->where('pageable_id', $fallbackUrl->pageable_id)
            ->whereNull('type')
            ->where('url', '!=', $requestedUrl)
            ->enabled()
            ->oldest('id')
            ->first();

        if (! $ownUrl instanceof PageUrl) {
            return null;
        }

        $site->loadMissing('siteDomains');
        $siteDomain = $site->siteDomains->first(
            static fn (SiteDomain $domain): bool => $domain->language_id === $language->getKey() && $domain->status,
        );

        // Without an enabled domain for the language the URL has no address to move to: answer not found.
        if ($siteDomain === null) {
            return null;
        }

        $ownUrl->setRelation('siteDomain', $siteDomain);

        return $ownUrl;
    }

    /**
     * @return Pageable<Model>|null
     */
    private function resolvePage(
        PageUrl $pageUrl,
        Site $site,
        Language $language,
        ?int $revisionPageId,
    ): ?Pageable {
        $pageableId = $revisionPageId ?? $pageUrl->pageable_id;

        if ($pageUrl->pageable_type === null || $pageableId === null) {
            return null;
        }

        $modelClass = Relation::getMorphedModel($pageUrl->pageable_type) ?? $pageUrl->pageable_type;

        if (! is_subclass_of($modelClass, Model::class)) {
            return null;
        }

        /** @var class-string<Model> $modelClass */
        if (! $this->revisionBelongsToPageUrl($modelClass, $pageUrl, $pageableId, $revisionPageId)) {
            return null;
        }

        $model = $this->applyPublicPageConstraints($modelClass::query(), $site)
            ->whereKey($pageableId)
            ->with([
                'layout',
                'pageUrls',
                'blueprint',
                // Every translation row travels with the page: the head's hreflang cluster
                // pairs page URLs with real translations, and ResolveTranslationAction picks
                // the requested or fallback translation from this set without a query.
                'translations',
            ])
            ->first();

        if (! $model instanceof Pageable) {
            return null;
        }

        // Each URL and translation carries its language, reusing the request language
        // and reading any other languages once (not once per relation).
        HydratePageLanguagesAction::run($model, [$language]);

        $this->setResolvedUrlRelations($model, $pageUrl, $site);

        return $model;
    }

    /**
     * @template TDeclaringModel of Model
     *
     * @param  Pageable<TDeclaringModel>  $page
     */
    private function setResolvedUrlRelations(Pageable $page, PageUrl $pageUrl, Site $site): void
    {
        $site->loadMissing('siteDomains');

        // A sibling URL whose language domain is disabled keeps a null relation, so the head's
        // hreflang cluster and any language switcher skip it instead of linking to a dead host.
        foreach ($page->getRelation('pageUrls') as $relatedPageUrl) {
            $relatedPageUrl->setRelation(
                'siteDomain',
                $site->siteDomains->first(
                    static fn (SiteDomain $domain): bool => $domain->status && $domain->language_id === $relatedPageUrl->language_id,
                ),
            );
        }

        // The URL being served was reached through its own domain, so it keeps that domain even if
        // it has since been disabled: its canonical must not throw or vanish mid-request.
        $pageUrl->setRelation(
            'siteDomain',
            $site->siteDomains->first(
                static fn (SiteDomain $domain): bool => $domain->language_id === $pageUrl->language_id && $domain->status,
            ) ?? $site->siteDomains->firstWhere('language_id', $pageUrl->language_id),
        );

        $page->setRelation('pageUrl', $pageUrl);
    }

    private function usableResolvedPageUrl(?PageUrl $pageUrl, Site $site, Language $language, string $url): ?PageUrl
    {
        if (! $pageUrl instanceof PageUrl) {
            return null;
        }

        if ($pageUrl->site_id !== $site->getKey()) {
            return null;
        }

        if ($pageUrl->language_id !== $language->getKey()) {
            return null;
        }

        if (! PageUrlSpelling::isOwn($pageUrl->url, $url)) {
            return null;
        }

        if (! $pageUrl->status || $pageUrl->type === UrlTypeEnum::Redirect) {
            return null;
        }

        return $pageUrl;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function revisionBelongsToPageUrl(string $modelClass, PageUrl $pageUrl, int|string $pageableId, ?int $revisionPageId): bool
    {
        if ($revisionPageId === null || (int) $pageableId === (int) $pageUrl->pageable_id) {
            return true;
        }

        if ($modelClass !== Page::class) {
            return false;
        }

        $baseUuid = Page::query()
            ->whereKey($pageUrl->pageable_id)
            ->value('uuid');

        if (! is_string($baseUuid) || $baseUuid === '') {
            return false;
        }

        return Page::query()
            ->whereKey($revisionPageId)
            ->where('uuid', $baseUuid)
            ->exists();
    }

    private function applyPublicPageConstraints(BuilderContract $query, Site $site): BuilderContract
    {
        return $query
            ->where('site_id', $site->getKey())
            ->whereHas('blueprint', fn (BuilderContract $blueprintQuery): BuilderContract => $blueprintQuery->enabled()->accessible())
            ->publishedDate();
    }

    /**
     * Record why a public URL failed to resolve to a renderable page.
     *
     * Kept at debug level and limited to ids + a coded reason so it never leaks
     * authoring detail into anonymous output, while still naming the exact gate
     * that dropped the page (which is what turns a 404 investigation from hours
     * of elimination into a single log line).
     */
    private function logResolutionFailure(Site $site, string $url, string $reason): void
    {
        Log::debug('Public page did not resolve.', [
            'site_id' => $site->getKey(),
            'url' => $url,
            'reason' => $reason,
        ]);
    }

    private function missing(Site $site, Language $language, ?PageUrl $translatedUrl = null): PublicPageResolutionData
    {
        return new PublicPageResolutionData(
            page: null,
            site: $site,
            language: $language,
            layout: null,
            fields: new PublicPageFieldsData,
            translatedUrl: $translatedUrl,
        );
    }
}
