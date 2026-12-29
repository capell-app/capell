<?php

declare(strict_types=1);

namespace Capell\Frontend\Http\Controllers;

use Capell\Core\Actions\SiteDomains\ResolveSiteDomainAction;
use Capell\Core\Data\SiteDomains\SiteRequestTargetData;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\SiteDomains\SiteDomainAddressing;
use Capell\Core\Support\Url\RedirectContext;
use Capell\Core\Support\Url\RedirectTargetPolicy;
use Capell\Frontend\Support\Loader\SiteLoader;
use Capell\Frontend\Support\Locale\AcceptLanguageMatcher;
use Capell\Frontend\Support\Locale\VisitorLanguageCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records the visitor's one explicit language signal and forwards them on.
 *
 * The language switcher is rendered by the theme, which lives outside this
 * package, so the mechanism has to be callable from plain markup: a link.
 * Wrapping the switcher's existing href in this route is the whole integration.
 *
 * `to` is an address of the site itself: on the host the visitor is on, or on another
 * domain of the same site. Anything else leads to the home page.
 */
final class LanguagePreferenceController
{
    public function __construct(
        private readonly VisitorLanguageCookie $cookie,
        private readonly AcceptLanguageMatcher $matcher,
    ) {}

    public function __invoke(Request $request): RedirectResponse
    {
        $target = $this->safeTarget($request);
        $tag = $this->matcher->normalise((string) $request->query('language', ''));

        $response = new RedirectResponse($target, Response::HTTP_FOUND);

        if ($tag !== '' && preg_match('/^[a-z]{2,8}(-[a-z0-9]{2,8})*$/', $tag) === 1) {
            $response->headers->setCookie($this->cookie->make($tag, $request->isSecure()));
        }

        // Never cache the act of recording a preference.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function safeTarget(Request $request): string
    {
        $to = $request->query('to');
        $fallback = $request->getSchemeAndHttpHost() . '/';

        if (! is_string($to) || ! (new RedirectTargetPolicy)->validate($to, new RedirectContext(allowRelative: false))->allowed()) {
            return $fallback;
        }

        $sites = SiteLoader::getSites();

        if ($sites->isEmpty()) {
            return $fallback;
        }

        try {
            $target = SiteRequestTargetData::fromUrl($to);
            $resolution = ResolveSiteDomainAction::run($target, $sites);
        } catch (InvalidArgumentException) {
            return $fallback;
        }

        if ($resolution === null || ! $this->belongsToVisitedSite($target, $resolution->siteDomain, $sites, $request)) {
            return $fallback;
        }

        // The origin as the site writes it, then the rest of the target as given.
        return $target->origin->rootUrl() . preg_replace('~^[^:]+://[^/?#]*~', '', $to);
    }

    /**
     * The target is on the host the visitor is on, or on the host the site's own links to that domain
     * carry, which for a domain saved as "use host domain" is the host of APP_URL.
     *
     * @param  Collection<int, Site>  $sites
     */
    private function belongsToVisitedSite(SiteRequestTargetData $target, SiteDomain $siteDomain, Collection $sites, Request $request): bool
    {
        $visitedHost = SiteDomainAddressing::normalizeHost($request->getHost());

        if ($target->origin->host === $visitedHost) {
            return true;
        }

        if ($target->origin->host !== SiteRequestTargetData::fromUrl($siteDomain->root_url)->origin->host) {
            return false;
        }

        return $sites->firstWhere('id', $siteDomain->site_id)?->siteDomains->contains(
            fn (SiteDomain $domain): bool => $domain->status
                && in_array(SiteDomainAddressing::normalizeHost($domain->getRawOriginal('domain')), [null, $visitedHost], true),
        ) ?? false;
    }
}
