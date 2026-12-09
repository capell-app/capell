<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Redirects;

use Capell\Admin\Data\Redirects\RedirectTestResultData;
use Capell\Admin\Enums\RedirectTestOutcomeEnum;
use Capell\Admin\Support\Redirects\RedirectSourceUrl;
use Capell\Core\Exceptions\OutboundRequestRefusedException;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Http\OutboundHttp;
use Capell\Core\Support\Http\OutboundHttpPolicy;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Redirects\PageUrlRedirectHitRecorder;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Requests a redirect's source address from the server without letting the client follow
 * redirects, then follows each Location itself (up to MAX_HOPS) so every hop is checked
 * and a loop is caught. Only hosts that belong to the site's own domains are requested: a
 * Location on any other host is reported as where the chain ends, and never fetched, so the
 * check cannot be used to reach a third party. Every hop goes through the outbound guard,
 * which refuses private, loopback and link-local addresses and pins the checked address. The
 * one exception is a local environment, where the site's own domain may resolve to this machine.
 *
 * @method static RedirectTestResultData run(PageUrl $redirect)
 */
final class TestRedirectAction
{
    use AsFake;
    use AsObject;

    public const int MAX_HOPS = 5;

    /** The whole test, every hop included, must finish within this many seconds. */
    public const int TIMEOUT_SECONDS = 5;

    private const int MAX_BYTES = 2 * 1024 * 1024;

    /** Marks each request as a check, so the site does not count it as a visit to the redirect. */
    private const array CHECK_HEADERS = [PageUrlRedirectHitRecorder::CHECK_HEADER => '1'];

    public function handle(PageUrl $redirect): RedirectTestResultData
    {
        $sourceUrl = RedirectSourceUrl::for($redirect);

        if ($sourceUrl === null) {
            return new RedirectTestResultData(RedirectTestOutcomeEnum::NoDomain);
        }

        $ownHosts = $this->ownHosts($redirect);
        $ports = $this->allowedPorts($sourceUrl);
        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        $url = $sourceUrl;
        $visited = [$this->normalise($url)];
        $hops = 0;
        $firstStatus = null;
        $firstLocation = null;

        while (true) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                return $this->result(RedirectTestOutcomeEnum::Unreachable, $sourceUrl, $firstStatus, $firstLocation, $url, null, $hops);
            }

            try {
                $response = $this->request($url, max(1, (int) ceil($remaining)), $ownHosts, $ports);
            } catch (OutboundRequestRefusedException $exception) {
                if ($exception->reason === OutboundRequestRefusedException::REASON_SIZE) {
                    // The page answered with more than the download limit: it was reached.
                    $outcome = $hops === 0 ? RedirectTestOutcomeEnum::NotRedirecting : RedirectTestOutcomeEnum::Works;

                    return $this->result($outcome, $sourceUrl, $firstStatus, $firstLocation, $url, null, $hops);
                }

                $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));

                return $this->result(RedirectTestOutcomeEnum::Blocked, $sourceUrl, $firstStatus, $firstLocation, $url, null, $hops, $host);
            } catch (ConnectionException) {
                return $this->result(RedirectTestOutcomeEnum::Unreachable, $sourceUrl, $firstStatus, $firstLocation, $url, null, $hops);
            }

            $status = $response->status();
            $location = trim($response->header('Location'));
            $isRedirect = $status >= 300 && $status < 400 && $location !== '';

            if ($firstStatus === null) {
                $firstStatus = $status;
                $firstLocation = $location !== '' ? $location : null;
            }

            if (! $isRedirect) {
                $outcome = match (true) {
                    $hops === 0 => RedirectTestOutcomeEnum::NotRedirecting,
                    $status >= 400 => RedirectTestOutcomeEnum::ErrorPage,
                    default => RedirectTestOutcomeEnum::Works,
                };

                return $this->result($outcome, $sourceUrl, $firstStatus, $firstLocation, $url, $status, $hops);
            }

            $next = $this->resolveLocation($url, $location);
            $hops++;

            if (! in_array($this->hostOf($next), $ownHosts, true)) {
                // The chain leaves the site: report where it goes without requesting it.
                return $this->result(RedirectTestOutcomeEnum::Works, $sourceUrl, $firstStatus, $firstLocation, $next, null, $hops);
            }

            if (in_array($this->normalise($next), $visited, true)) {
                return $this->result(RedirectTestOutcomeEnum::Loop, $sourceUrl, $firstStatus, $firstLocation, $next, $status, $hops);
            }

            if ($hops >= self::MAX_HOPS) {
                return $this->result(RedirectTestOutcomeEnum::TooManyHops, $sourceUrl, $firstStatus, $firstLocation, $next, null, $hops);
            }

            $visited[] = $this->normalise($next);
            $url = $next;
        }
    }

    /**
     * @param  list<string>  $ownHosts
     * @param  list<int>  $ports
     */
    private function request(string $url, int $timeout, array $ownHosts, array $ports): Response
    {
        if (app()->environment('local') && in_array($this->hostOf($url), $ownHosts, true)) {
            // capell-security-scan: raw-http local environment only, for the site's own domain, which resolves to this machine.
            return Http::withoutRedirecting()->withHeaders(self::CHECK_HEADERS)->connectTimeout($timeout)->timeout($timeout)->get($url);
        }

        return OutboundHttp::guarded(new OutboundHttpPolicy(
            ports: $ports,
            maxRedirects: 0,
            maxBytes: self::MAX_BYTES,
            connectTimeoutSeconds: $timeout,
            timeoutSeconds: $timeout,
        ))->withHeaders(self::CHECK_HEADERS)->get($url);
    }

    /**
     * The site's own domains: the only hosts the test requests. In a local environment they
     * may also resolve to a private address, because development domains point at this machine.
     *
     * @return list<string>
     */
    private function ownHosts(PageUrl $redirect): array
    {
        return array_values(SiteAccess::forActor(auth()->user())
            ->query(SiteDomain::class)
            ->where('site_id', $redirect->site_id)
            ->get()
            ->map(static fn (SiteDomain $domain): string => strtolower((string) parse_url($domain->root_url, PHP_URL_HOST)))
            ->filter(static fn (string $host): bool => $host !== '')
            ->unique()
            ->all());
    }

    private function hostOf(string $url): string
    {
        return strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
    }

    /**
     * Ports for the site's own hosts: web ports, and the port the tested address itself uses.
     *
     * @return list<int>
     */
    private function allowedPorts(string $sourceUrl): array
    {
        $port = parse_url($sourceUrl, PHP_URL_PORT);

        return array_values(array_unique([80, 443, ...(is_int($port) ? [$port] : [])]));
    }

    private function resolveLocation(string $base, string $location): string
    {
        try {
            return (string) UriResolver::resolve(new Uri($base), new Uri($location));
        } catch (Throwable) {
            return $location;
        }
    }

    /** Compares addresses without a trailing slash, fragment or case difference in the host. */
    private function normalise(string $url): string
    {
        try {
            $uri = new Uri($url)->withFragment('');
            $uri = $uri->withHost(strtolower($uri->getHost()));

            return mb_rtrim((string) $uri, '/');
        } catch (Throwable) {
            return mb_rtrim($url, '/');
        }
    }

    private function result(
        RedirectTestOutcomeEnum $outcome,
        string $testedUrl,
        ?int $statusCode,
        ?string $location,
        ?string $finalUrl,
        ?int $finalStatusCode,
        int $hops,
        ?string $blockedHost = null,
    ): RedirectTestResultData {
        return new RedirectTestResultData(
            outcome: $outcome,
            testedUrl: $testedUrl,
            statusCode: $statusCode,
            location: $location,
            finalUrl: $finalUrl,
            finalStatusCode: $finalStatusCode,
            hops: $hops,
            blockedHost: $blockedHost,
        );
    }
}
