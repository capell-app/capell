<?php

declare(strict_types=1);

namespace Capell\Core\Support\Redirects;

use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Data\RedirectDecisionData;
use Capell\Core\Enums\RedirectStatusCodeEnum;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Url\RedirectTargetPolicy;
use Illuminate\Database\Eloquent\Builder;
use Override;

final class PageUrlRedirectResolver implements RedirectResolver
{
    public function __construct(
        private readonly PageUrlRedirectHitRecorder $redirectRecorder,
        private readonly RedirectTargetPolicy $targetPolicy = new RedirectTargetPolicy,
    ) {}

    #[Override]
    public function resolve(Site $site, Language $language, string $url, ?int $pageId = null, ?PageUrl $pageUrl = null): ?RedirectDecisionData
    {
        $pageUrl ??= $this->findPageUrl($site, $language, $url, $pageId);
        $isWildcardHomeRedirect = false;

        if (! $pageUrl instanceof PageUrl && $pageId === null) {
            $pageUrl = $this->findWildcardHomeRedirect($site, $language);
            $isWildcardHomeRedirect = $pageUrl instanceof PageUrl;
        }

        if (! $pageUrl instanceof PageUrl || ! $pageUrl->isRedirect()) {
            return null;
        }

        if ($pageUrl->hasTargetUrl()) {
            $targetUrl = $isWildcardHomeRedirect
                ? $this->appendRequestedPath((string) $pageUrl->target_url, $url)
                : (string) $pageUrl->target_url;

            if (! $this->targetPolicy->validate($targetUrl)->allowed()) {
                return null;
            }

            $this->redirectRecorder->recordHit($pageUrl);
            $statusCode = $pageUrl->getAttribute('status_code');

            return new RedirectDecisionData(
                targetUrl: $targetUrl,
                statusCode: $statusCode instanceof RedirectStatusCodeEnum ? $statusCode->value : 301,
                useSiteDomain: ! $pageUrl->isManualRedirect(),
            );
        }

        $targetPageUrl = $this->findCurrentPageUrl($site, $language, $pageUrl);

        if (! $targetPageUrl instanceof PageUrl || ! $this->targetPolicy->validate($targetPageUrl->url)->allowed()) {
            return null;
        }

        $this->redirectRecorder->recordHit($pageUrl);

        return new RedirectDecisionData(targetUrl: $targetPageUrl->url, statusCode: 301, useSiteDomain: true);
    }

    private function findPageUrl(Site $site, Language $language, string $url, ?int $pageId = null): ?PageUrl
    {
        $pageUrl = PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->where('url', $url)
            ->enabled()
            ->when($pageId, fn (Builder $query): Builder => $query->where('pageable_id', $pageId))
            ->first();

        // MySQL also finds other spellings of the address; SQLite and PostgreSQL do not.
        return $pageUrl instanceof PageUrl && $pageUrl->url === $url ? $pageUrl : null;
    }

    private function findWildcardHomeRedirect(Site $site, Language $language): ?PageUrl
    {
        return PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->where('url', '/*')
            ->activeRedirects()
            ->whereNotNull('target_url')
            ->where('target_url', '!=', '')
            ->first();
    }

    private function findCurrentPageUrl(Site $site, Language $language, PageUrl $redirectPageUrl): ?PageUrl
    {
        return PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->where('pageable_type', $redirectPageUrl->pageable_type)
            ->where('pageable_id', $redirectPageUrl->pageable_id)
            ->enabled()
            ->where(function (Builder $query): void {
                $query
                    ->whereNull('type')
                    ->orWhere('type', '!=', UrlTypeEnum::Redirect);
            })
            ->first();
    }

    private function appendRequestedPath(string $targetUrl, string $requestedPath): string
    {
        [$targetWithoutFragment, $fragment] = $this->splitOnce($targetUrl, '#');
        [$base, $targetQuery] = $this->splitOnce($targetWithoutFragment, '?');

        $target = rtrim($base, '/');
        $normalizedPath = $requestedPath === '' || $requestedPath === '/' ? '/' : '/' . ltrim($requestedPath, '/');

        if ($normalizedPath !== '/') {
            $target .= $normalizedPath;
        }

        $query = implode('&', array_filter([
            $targetQuery,
            (string) request()->server->get('QUERY_STRING', ''),
        ], static fn (string $part): bool => $part !== ''));

        if ($query !== '') {
            $target .= '?' . $query;
        }

        if ($fragment !== '') {
            $target .= '#' . $fragment;
        }

        return $target;
    }

    /**
     * Split on the first occurrence of the delimiter, returning the part before
     * it and the remainder. Query strings are kept as raw text so repeated keys
     * survive the merge.
     *
     * @return array{0: string, 1: string}
     */
    private function splitOnce(string $value, string $delimiter): array
    {
        $position = strpos($value, $delimiter);

        if ($position === false) {
            return [$value, ''];
        }

        return [substr($value, 0, $position), substr($value, $position + 1)];
    }
}
