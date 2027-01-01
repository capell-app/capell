<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Actions\ResolvePublicPageByUrlAction;
use Capell\Core\Actions\SiteDomains\ResolveSiteDomainUrlAction;
use Capell\Core\Contracts\AnswersPathsBelow;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Data\PublicPageFieldsData;
use Capell\Core\Data\PublicPageResolutionData;
use Capell\Core\Data\RedirectDecisionData;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Renderables\PageKinds;
use Capell\Core\Support\SiteDomains\SiteDomainAddressing;
use Capell\Core\Support\Url\PageUrlSpelling;
use Capell\Frontend\Data\OwnPageAddressData;
use Capell\Frontend\Data\PageResolutionData;
use Capell\Frontend\Data\PublicPageResolutionInputData;
use Capell\Frontend\Support\Cache\PublicUrlMissCache;
use Capell\Frontend\Support\Loader\PageLoader;
use Capell\Frontend\Support\Logging\FrontendLogger;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\HttpFoundation\Response;

final class ResolvePublicPageRequestAction
{
    use AsFake;
    use AsObject;

    private const int TRANSLATED_REDIRECT_MAX_AGE = 3600;

    public function __construct(private readonly FrontendLogger $logger) {}

    public function handle(PublicPageResolutionInputData $input): PageResolutionData
    {
        $rememberable = $input->revisionPageId === null && ! $input->wildcardAlreadyAttempted;

        if ($rememberable && PublicUrlMissCache::knowsMiss($input->site, $input->language, $input->url)) {
            return $this->missingPage($input, attemptedWildcard: true);
        }

        $pageUrl = $this->findPageUrl($input->site, $input->language, $input->url);
        $ownAddress = $pageUrl instanceof PageUrl ? null : FindOwnPageAddressAction::run($input->site, $input->language, $input->url);

        // A page at another spelling of this path comes before the pages and redirects that
        // answer for whole branches; one that answers for a branch itself waits its turn.
        if ($ownAddress instanceof OwnPageAddressData && (! $ownAddress->isWildcard || $ownAddress->onlyLastPartDiffers)) {
            $resolution = $this->resolveOwnAddress($input, $ownAddress);

            if ($this->isAnswer($resolution)) {
                return $resolution;
            }
        }

        $wildcardResolution = $this->resolveAsWritten($input, $pageUrl);

        if ($this->isAnswer($wildcardResolution)) {
            return $wildcardResolution;
        }

        if ($ownAddress instanceof OwnPageAddressData && $ownAddress->isWildcard && ! $ownAddress->onlyLastPartDiffers) {
            $resolution = $this->resolveOwnAddress($input, $ownAddress);

            if ($this->isAnswer($resolution)) {
                return $resolution;
            }
        }

        $languageRedirect = $this->redirectToLanguagePath($input);

        if ($languageRedirect instanceof RedirectResponse) {
            return new PageResolutionData(page: null, redirect: $languageRedirect);
        }

        if ($this->pointsAtTrashedPage($input->site, $input->language, $input->url)) {
            $this->logger->info('[Frontend] URL belonged to a trashed page; answering 410');

            $errorPage = $input->abortMissingForBot
                ? null
                : ResolveSystemPageAction::run(PageTypeEnum::NotFound->value, $input->site, $input->language);

            return new PageResolutionData(
                page: $errorPage,
                attemptedWildcard: $wildcardResolution->attemptedWildcard,
                isErrorPage: $errorPage instanceof Pageable,
                gone: true,
            );
        }

        if ($rememberable) {
            PublicUrlMissCache::rememberMiss($input->site, $input->language, $input->url);
        }

        return $this->missingPage($input, $wildcardResolution->attemptedWildcard);
    }

    /** The redirect made for exactly this path, for an address where no page can be. */
    public function redirectOnly(PublicPageResolutionInputData $input): ?RedirectResponse
    {
        $remembered = 'redirect:' . $input->url;

        if (PublicUrlMissCache::knowsMiss($input->site, $input->language, $remembered)) {
            return null;
        }

        $redirect = $this->resolveRedirect($input->site, $input->language, $input->url, null);

        if ($redirect instanceof RedirectResponse && ! $this->leadsBack($input, $redirect)) {
            return $redirect;
        }

        PublicUrlMissCache::rememberMiss($input->site, $input->language, $remembered);

        return null;
    }

    private function isAnswer(PageResolutionData $resolution): bool
    {
        return $resolution->page instanceof Pageable || $resolution->redirect instanceof RedirectResponse;
    }

    /** The page or redirect that answers this path, at the path itself or for the branch it is on. */
    private function resolveAsWritten(PublicPageResolutionInputData $input, ?PageUrl $pageUrl): PageResolutionData
    {
        $resolution = $this->resolveAtPath($input, $pageUrl);

        return $this->isAnswer($resolution) ? $resolution : $this->resolveViaWildcard($input);
    }

    /** The page or redirect at exactly this path. */
    private function resolveAtPath(PublicPageResolutionInputData $input, ?PageUrl $pageUrl): PageResolutionData
    {
        $redirect = $this->resolveRedirect($input->site, $input->language, $input->url, $pageUrl);

        // One that names this path, for example in its encoded form, would send it to itself.
        if ($redirect instanceof RedirectResponse && ! $this->leadsBack($input, $redirect)) {
            return new PageResolutionData(page: null, redirect: $redirect);
        }

        $resolution = $this->resolvePage($input, $pageUrl);

        if ($resolution->page instanceof Pageable) {
            return new PageResolutionData(page: $this->canBeShown($resolution->page) ? $resolution->page : null);
        }

        // Only for the log line. A record type whose extension is gone has no class to load.
        $recordType = $pageUrl?->pageable_type;

        if ($pageUrl instanceof PageUrl
            && $pageUrl->type === null
            && is_string($recordType)
            && class_exists(Relation::getMorphedModel($recordType) ?? $recordType)) {
            $unshown = $pageUrl->pageable;

            if ($unshown instanceof Pageable) {
                $this->canBeShown($unshown);
            }
        }

        $translatedRedirect = $this->redirectToTranslatedUrl($input, $resolution);

        if ($translatedRedirect instanceof RedirectResponse) {
            return new PageResolutionData(page: null, redirect: $translatedRedirect);
        }

        return new PageResolutionData(page: null);
    }

    /**
     * False while the extension that shows this kind of page is off or gone.
     *
     * @param  Pageable<Model>  $page
     */
    private function canBeShown(Pageable $page): bool
    {
        $pageKinds = resolve(PageKinds::class);
        $missing = $pageKinds->missingComponent($page);

        if ($missing === null) {
            return true;
        }

        $pageKinds->logMissing($missing);

        return false;
    }

    /**
     * Each page has one address, for search engines and stored copies. A path that spells it
     * differently moves permanently to the page's own address on the same domain, but only
     * when that address shows a page. A route of its own keeps the path it was given.
     */
    private function resolveOwnAddress(PublicPageResolutionInputData $input, OwnPageAddressData $ownAddress): PageResolutionData
    {
        $ownInput = new PublicPageResolutionInputData(
            site: $input->site,
            language: $input->language,
            url: $ownAddress->url,
            revisionPageId: $input->revisionPageId,
            wildcardAlreadyAttempted: $input->wildcardAlreadyAttempted,
            abortMissingForBot: $input->abortMissingForBot,
            request: $input->request,
            redirectToOwnAddress: $input->redirectToOwnAddress,
        );
        $pageUrl = $this->findPageUrl($input->site, $input->language, $ownAddress->url);
        // A page that is not shown at its own address leaves the path as typed to the wildcard page above it.
        $resolution = $ownAddress->isWildcard ? $this->resolveAsWritten($ownInput, $pageUrl) : $this->resolveAtPath($ownInput, $pageUrl);

        // A stored redirect from one spelling to another would send this path to itself.
        if ($resolution->redirect instanceof RedirectResponse && $this->leadsBack($input, $resolution->redirect)) {
            return new PageResolutionData(page: null);
        }

        if (! $resolution->page instanceof Pageable || ! $input->redirectToOwnAddress || $input->revisionPageId !== null) {
            return $resolution;
        }

        return new PageResolutionData(page: null, redirect: $this->movedTo($input, $this->onRequestedDomain($input->site, $input->language, $ownAddress->url)));
    }

    /** Whether the redirect names the path that was asked for, with or without a query. */
    private function leadsBack(PublicPageResolutionInputData $input, RedirectResponse $redirect): bool
    {
        $target = $redirect->getTargetUrl();
        $requested = $this->onRequestedDomain($input->site, $input->language, $input->url);
        $host = parse_url($target, PHP_URL_HOST);

        if (is_string($host) && strcasecmp($host, (string) (parse_url($requested, PHP_URL_HOST) ?: $input->request?->getHost())) !== 0) {
            return false;
        }

        $port = parse_url($target, PHP_URL_PORT);

        if (is_int($port) && $input->request instanceof Request && $port !== (int) $input->request->getPort()) {
            return false;
        }

        $path = static fn (string $url): string => PageUrlSpelling::encoded(PageUrlSpelling::singleSlashes((string) preg_replace('~^(?:[a-z][a-z0-9+.-]*:)?//[^/?#]*|[?#].*$~is', '', $url)));

        return $path($target) === $path($requested);
    }

    /**
     * A language that lives at a path of the site's domain, asked for in another letter case
     * (/FR/contact for /fr/contact). Where it leads is decided by the next request.
     */
    private function redirectToLanguagePath(PublicPageResolutionInputData $input): ?RedirectResponse
    {
        $current = $input->site->relationLoaded('siteDomain') ? $input->site->getRelation('siteDomain') : null;

        if (! $input->redirectToOwnAddress
            || ! $current instanceof SiteDomain
            || ! $input->site->relationLoaded('siteDomains')) {
            return null;
        }

        $segments = PageUrlSpelling::segments($input->url);
        $above = rtrim(SiteDomainAddressing::normalizePath($current->path), '/') . '/';

        $mounts = $input->site->siteDomains
            ->filter(static fn (SiteDomain $domain): bool => $domain->status && $domain->domain === $current->domain)
            ->map(static fn (SiteDomain $domain): string => SiteDomainAddressing::normalizePath($domain->path))
            // One with letters that a browser encodes is not found at the address a browser sends.
            ->filter(static fn (string $mount): bool => $mount !== $above && str_starts_with($mount, $above) && PageUrlSpelling::encoded($mount) === $mount)
            ->map(static fn (string $mount): string => '/' . substr($mount, strlen($above)));

        foreach ($mounts as $mount) {
            $length = count(PageUrlSpelling::segments($mount));
            $requestedMount = '/' . implode('/', array_slice($segments, 0, $length));

            if ($requestedMount !== $mount && PageUrlSpelling::matches($mount, $requestedMount)) {
                return $this->movedTo($input, ResolveSiteDomainUrlAction::run($current, $mount . '/' . implode('/', array_slice($segments, $length))));
            }
        }

        return null;
    }

    private function movedTo(PublicPageResolutionInputData $input, string $target): RedirectResponse
    {
        $target = rtrim($target, '/') === '' ? '/' : rtrim($target, '/');
        // As sent: Laravel's own query string is sorted, and drops repeated keys.
        $query = (string) $input->request?->server->get('QUERY_STRING', '');

        $response = new RedirectResponse($query === '' ? $target : $target . '?' . $query, Response::HTTP_MOVED_PERMANENTLY);
        // An owner can give the page another address, so no browser keeps the move for ever.
        // Private, because the session has started by now and adds its cookie to this answer.
        $response->headers->set('Cache-Control', 'private, max-age=' . self::TRANSLATED_REDIRECT_MAX_AGE);

        return $response;
    }

    private function missingPage(PublicPageResolutionInputData $input, bool $attemptedWildcard): PageResolutionData
    {
        if ($input->abortMissingForBot) {
            $this->logger->info('[Frontend] Page not found for bot request; aborting 404');

            return new PageResolutionData(
                page: null,
                shouldAbort404: true,
                attemptedWildcard: $attemptedWildcard,
            );
        }

        $this->logger->info('[Frontend] Page not found, falling back to error page');

        $errorPage = ResolveSystemPageAction::run(PageTypeEnum::NotFound->value, $input->site, $input->language);

        if (! $errorPage instanceof Pageable) {
            $this->logger->error('[Frontend] No error page found; aborting 404');

            return new PageResolutionData(
                page: null,
                shouldAbort404: true,
                attemptedWildcard: $attemptedWildcard,
            );
        }

        return new PageResolutionData(
            page: $errorPage,
            attemptedWildcard: $attemptedWildcard,
            isErrorPage: true,
        );
    }

    /**
     * A path that only ever belonged to a fallback language's page, once that page has a
     * translation in the requested language, moves permanently to the translated URL
     * instead of answering not found, so shared links and indexed copies keep working.
     */
    private function redirectToTranslatedUrl(PublicPageResolutionInputData $input, PublicPageResolutionData $resolution): ?RedirectResponse
    {
        if ($input->revisionPageId !== null || ! $resolution->translatedUrl instanceof PageUrl) {
            return null;
        }

        $target = $resolution->translatedUrl->full_url;

        if (! is_string($target) || $target === '') {
            return null;
        }

        $query = (string) $input->request?->getQueryString();

        $response = new RedirectResponse($query === '' ? $target : $target . '?' . $query, Response::HTTP_MOVED_PERMANENTLY);

        // Derived from translation state an editor can reverse (removing or disabling the
        // translation), unlike a stored redirect row an editor chose. A bounded lifetime
        // keeps browsers and caches from holding a stale move after that.
        $response->headers->set('Cache-Control', 'public, max-age=' . self::TRANSLATED_REDIRECT_MAX_AGE);

        return $response;
    }

    private function resolvePage(PublicPageResolutionInputData $input, ?PageUrl $pageUrl): PublicPageResolutionData
    {
        $resolution = ResolvePublicPageByUrlAction::run(
            $input->site,
            $input->language,
            $input->url,
            $input->revisionPageId,
            $pageUrl,
        );

        if (! $resolution->found() && $input->revisionPageId !== null) {
            $this->logger->debug('[Frontend] Revision not found, falling back to base page', [
                'baseUrl' => $input->url,
            ]);

            $resolution = ResolvePublicPageByUrlAction::run(
                $input->site,
                $input->language,
                $input->url,
                null,
                $pageUrl,
            );
        }

        $matchedUrl = $resolution->page instanceof Model && $resolution->page->relationLoaded('pageUrl')
            ? $resolution->page->getRelation('pageUrl')
            : null;

        // MySQL also finds a page at another spelling of its address, which is not its own.
        if ($matchedUrl instanceof PageUrl && ! PageUrlSpelling::isOwn($matchedUrl->url, (string) $resolution->fields->url)) {
            $resolution = new PublicPageResolutionData(
                page: null,
                site: $input->site,
                language: $input->language,
                layout: null,
                fields: new PublicPageFieldsData,
            );
        }

        if (! $resolution->page instanceof Pageable) {
            $this->logger->info('[Frontend] Page not found; attempting wildcard lookup', [
                'url' => $input->url,
                'revisionPageId' => $input->revisionPageId,
            ]);
        }

        return $resolution;
    }

    private function resolveRedirect(Site $site, Language $language, string $url, ?PageUrl $pageUrl): ?RedirectResponse
    {
        $redirectDecision = resolve(RedirectResolver::class)->resolve(
            site: $site,
            language: $language,
            url: $url,
            pageUrl: $pageUrl,
        );

        if (! $redirectDecision instanceof RedirectDecisionData) {
            return null;
        }

        // Site URL rewriting would duplicate a resolved mount or replace an external origin.
        $response = $redirectDecision->useSiteDomain
            ? new RedirectResponse($this->onRequestedDomain($site, $language, $redirectDecision->targetUrl), $redirectDecision->statusCode)
            : redirect($redirectDecision->targetUrl, $redirectDecision->statusCode);

        // A page can go back to an address it had. A browser that kept the move would then go in circles.
        $response->headers->set('Cache-Control', 'private, no-cache');

        return $response;
    }

    private function onRequestedDomain(Site $site, Language $language, string $url): string
    {
        $siteDomain = $site->relationLoaded('siteDomain') ? $site->getRelation('siteDomain') : null;

        if ($siteDomain instanceof SiteDomain
            && $siteDomain->site_id === $site->getKey()
            && $siteDomain->language_id === $language->getKey()
            // An address that ends in a colon and digits cannot be parsed, and has no host either.
            && ! is_string(parse_url($url, PHP_URL_HOST))) {
            return ResolveSiteDomainUrlAction::run($siteDomain, $url);
        }

        return $url;
    }

    /**
     * A deleted page leaves its URLs behind, trashed with it; other page types, such as
     * articles, leave them as they were. Restoring the page ends the 410 either way.
     */
    private function pointsAtTrashedPage(Site $site, Language $language, string $url): bool
    {
        $normalizedUrl = $url === '' || $url === '/' ? '/' : '/' . trim($url, '/');

        $types = array_values(array_filter(
            ResolvePublicPageableMorphTypesAction::run(),
            static fn (string $type): bool => in_array(
                SoftDeletes::class,
                class_uses_recursive(Relation::getMorphedModel($type) ?? $type),
                true,
            ),
        ));

        // Compared here as well: MySQL also finds other spellings of the address.
        return $types !== [] && PageUrl::withTrashed()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->whereIn('url', PageUrlSpelling::ownValues($normalizedUrl))
            ->whereHasMorph(
                'pageable',
                $types,
                fn (BuilderContract $query): BuilderContract => $query->onlyTrashed()
                    ->where('site_id', $site->getKey())
                    ->whereHas('blueprint', static fn (Builder $blueprint): Builder => $blueprint->scopes(['accessible']))
                    // Still a draft or waiting for its date when it was deleted: visitors never saw it.
                    ->where(fn (BuilderContract $published): BuilderContract => $published
                        ->whereNull('visible_from')
                        ->orWhereColumn('visible_from', '<=', 'deleted_at')),
            )
            ->pluck('url')
            ->contains(static fn (string $stored): bool => PageUrlSpelling::isOwn($stored, $normalizedUrl));
    }

    private function findPageUrl(Site $site, Language $language, string $url): ?PageUrl
    {
        $normalizedUrl = $url === '' || $url === '/' ? '/' : '/' . trim($url, '/');

        // MySQL also finds other spellings of the address; SQLite and PostgreSQL do not.
        return PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->whereIn('url', PageUrlSpelling::ownValues($normalizedUrl))
            ->enabled()
            ->orderBy('id')
            ->get()
            ->filter(static fn (PageUrl $pageUrl): bool => PageUrlSpelling::isOwn($pageUrl->url, $normalizedUrl))
            ->sortBy(static fn (PageUrl $pageUrl): int => $pageUrl->url === $normalizedUrl ? 0 : 1)
            ->first();
    }

    private function resolveViaWildcard(PublicPageResolutionInputData $input): PageResolutionData
    {
        if ($input->wildcardAlreadyAttempted) {
            return new PageResolutionData(page: null);
        }

        $pageUrl = $this->findWildcardPageUrl($input->site, $input->language, $input->url);

        if (! $pageUrl instanceof PageUrl) {
            $this->logger->debug('[Frontend] Wildcard lookup failed', ['url' => $input->url]);

            return new PageResolutionData(page: null, attemptedWildcard: true);
        }

        if (! is_string($pageUrl->pageable_type) || ! is_numeric($pageUrl->pageable_id)) {
            $this->logger->debug('[Frontend] Wildcard lookup found a non-page url record', [
                'url' => $input->url,
                'pageUrl' => $pageUrl->full_url,
            ]);

            return new PageResolutionData(page: null, attemptedWildcard: true);
        }

        $page = PageLoader::loadPage(
            type: $pageUrl->pageable_type,
            id: (int) $pageUrl->pageable_id,
            site: $input->site,
            language: $input->language,
        );

        if (! $page instanceof Pageable || ! $this->canBeShown($page)) {
            return new PageResolutionData(page: null, attemptedWildcard: true);
        }

        if ($page->url_params === null) {
            $this->logger->info('[Frontend] Wildcard lookup found but page has no url_params defined, returning 404', [
                'url' => $input->url,
                'pageUrl' => $pageUrl->full_url,
            ]);

            return new PageResolutionData(page: null, attemptedWildcard: true);
        }

        $pageUrl->setRelation('pageable', $page);
        $pageUrl->setRelation('siteDomain', $input->site->siteDomain);

        $this->logger->info('[Frontend] Wildcard lookup found', [
            'url' => $input->url,
            'pageUrl' => $pageUrl->full_url,
        ]);

        $pattern = rtrim($pageUrl->url, '/');
        $requestPath = rtrim($input->url, '/');
        $patternSegments = explode('/', $pattern);
        $requestSegments = explode('/', $requestPath);
        $hasWildcard = in_array('*', $patternSegments, true) && count($requestSegments) > count($patternSegments);

        $urlParts = ParseWildcardPageUrlAction::run(
            $pageUrl,
            $input->url,
            [],
            config('paginateroute.mode'),
            ['enforceInvalidPageValue' => $this->shouldEnforceInvalidPageValue($page)],
        );

        if (($urlParts['invalidPagination'] ?? false) === true) {
            $this->logger->debug('[Frontend] Wildcard pagination is invalid', ['url' => $input->url]);

            return new PageResolutionData(page: null, attemptedWildcard: true);
        }

        if (! isset($urlParts['params']) && ! $hasWildcard) {
            $this->logger->debug('[Frontend] Wildcard params extraction failed', ['url' => $input->url]);

            return new PageResolutionData(page: null, attemptedWildcard: true);
        }

        $params = $urlParts['params'] ?? [];

        // Fail closed when a wildcard page declares only positional/label
        // url_params (no free-form "slug" segment) yet the requested path
        // resolved none of them. Such a path does not genuinely match the
        // page's declared shape, so it must 404 instead of silently serving
        // the wildcard/home-level page. Slug pages are exempt: they legitimately
        // extract no params here and resolve the concrete record downstream.
        if ($params === [] && ! array_key_exists('slug', $page->url_params ?? [])) {
            $this->logger->info('[Frontend] Wildcard page declares params but none matched the path, returning 404', [
                'url' => $input->url,
                'pageUrl' => $pageUrl->full_url,
            ]);

            return new PageResolutionData(page: null, attemptedWildcard: true);
        }

        if ($page instanceof AnswersPathsBelow && ! $page->answersPathBelow($this->pathBelow($pageUrl->url, $input->url))) {
            $this->logger->info('[Frontend] Page does not answer this path below its address, returning 404', [
                'url' => $input->url,
                'pageUrl' => $pageUrl->full_url,
            ]);

            return new PageResolutionData(page: null, attemptedWildcard: true);
        }

        $slug = isset($urlParts['pageSlug']) && is_string($urlParts['pageSlug'])
            ? $urlParts['pageSlug']
            : null;
        $pageQuery = isset($params['page']) && $params['page'] !== ''
            ? (string) $params['page']
            : null;

        return new PageResolutionData(
            page: $page,
            attemptedWildcard: true,
            params: $params,
            slug: $slug,
            routeUri: $pageQuery !== null ? $pageUrl->url : null,
            pageQuery: $pageQuery,
        );
    }

    private function findWildcardPageUrl(Site $site, Language $language, string $url, int $limit = 2): ?PageUrl
    {
        $urlParts = explode('/', mb_trim($url, '/'));
        array_pop($urlParts);

        $attempts = 0;

        while (count($urlParts) >= 1 && $attempts < $limit) {
            $attempts++;
            $urlPart = '/' . implode('/', $urlParts) . '/*';

            $pageUrl = $this->getWildcardPageUrl($site, $language, $urlPart);

            if (! $pageUrl instanceof PageUrl) {
                if (count($urlParts) === 1) {
                    $homeLevelUrl = '/' . implode('/', $urlParts);
                    $pageUrl = $this->findPageUrl($site, $language, $homeLevelUrl);

                    if ($pageUrl instanceof PageUrl) {
                        return $pageUrl;
                    }
                } else {
                    $pageUrl = $this->getWildcardPageUrl($site, $language, '/' . implode('/', $urlParts));

                    if ($pageUrl instanceof PageUrl && $this->takesPathsBelow($pageUrl)) {
                        return $pageUrl;
                    }
                }

                array_pop($urlParts);

                continue;
            }

            return $pageUrl;
        }

        return null;
    }

    /**
     * Whether a page stored without a star answers paths below its own address. One that does not
     * leaves the path to the pages above it. A page that looks a record up by its slug needs the star.
     */
    private function takesPathsBelow(PageUrl $pageUrl): bool
    {
        $page = $pageUrl->loadMissing('pageable.blueprint')->getRelation('pageable');
        $params = $page instanceof Pageable ? ($page->url_params ?? []) : [];

        return $params !== [] && ! array_key_exists('slug', $params);
    }

    /** What the requested path adds to the page's address, without slashes at either end. */
    private function pathBelow(string $pageUrl, string $url): string
    {
        $address = array_filter(explode('/', trim($pageUrl, '/')), static fn (string $segment): bool => $segment !== '*');

        return implode('/', array_slice(explode('/', trim($url, '/')), count($address)));
    }

    private function getWildcardPageUrl(Site $site, Language $language, string $url): ?PageUrl
    {
        $publicPageableMorphTypes = ResolvePublicPageableMorphTypesAction::run();

        if ($publicPageableMorphTypes === []) {
            return null;
        }

        $pageUrl = PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->where('url', $url)
            ->whereNull('type')
            ->enabled()
            ->whereIn('pageable_type', $publicPageableMorphTypes)
            ->whereHasMorph(
                'pageable',
                $publicPageableMorphTypes,
                fn (BuilderContract $pageableQuery): BuilderContract => $pageableQuery
                    ->whereHas('blueprint', fn (BuilderContract $blueprintQuery): BuilderContract => $blueprintQuery->enabled()->scopes(['showable']))
                    // Asked here as well as on loading, because a page that was open a moment ago can still be remembered as open.
                    ->publishedDate(),
            )
            ->first();

        if (! $pageUrl instanceof PageUrl || ! PageUrlSpelling::isOwn($pageUrl->url, $url)) {
            return null;
        }

        $this->setPageUrlRelations($pageUrl, $site, $language);

        return $pageUrl;
    }

    private function setPageUrlRelations(PageUrl $pageUrl, Site $site, Language $language): void
    {
        $pageUrl->setRelation('site', $site);
        $pageUrl->setRelation('language', $language);
    }

    private function shouldEnforceInvalidPageValue(Pageable $page): bool
    {
        $urlParams = $page->url_params ?? [];

        if (array_key_exists('slug', $urlParams)) {
            return false;
        }

        $nonSlugKeys = array_values(array_filter(array_keys($urlParams), fn (string $key): bool => $key !== 'slug'));

        return $nonSlugKeys === ['page'] && (string) ($urlParams['page'] ?? '') === 'int';
    }
}
