<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Auth;

use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\SiteDomains\SiteDomainAddressing;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Keeps the links in account emails (password reset, email verification, invitation, sign-in link)
 * on an address this installation is set up for: APP_URL, the address the application itself forces
 * on its links, the admin domain, a panel's own domain, the domain of the application's own account
 * pages or an active site domain. A link on any other address moves to APP_URL and is signed for it.
 *
 * It works from the link and not from the current request, so an email sent by a queue worker is
 * treated the same. Packages that send account emails pass their links through it as well.
 */
final readonly class AccountLinkAddress
{
    private const string NOTICE_KEY = 'capell-admin:account-link-address:moved';

    private const int NOTICE_DAYS = 7;

    /** A link that PHP and every browser read the same way: only a host and a port before the path. */
    private const string PLAIN_LINK = '~^(?<scheme>[Hh][Tt][Tt][Pp][Ss]?)://(?<host>\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._-]+)(?::(?<port>[0-9]{1,5}))?(?<path>(?:/[^\x00-\x1f\x7f\\\\?#]*)?)(?:\?(?<query>[^\x00-\x1f\x7f#]*))?(?:#[^\x00-\x1f\x7f]*)?$~uD';

    /** The same link when its address is known, otherwise the link moved to a known address. */
    public function trusted(string $url): string
    {
        if (preg_match(self::PLAIN_LINK, $url, $parts, PREG_UNMATCHED_AS_NULL) !== 1 || (int) $parts['port'] > 65535) {
            $this->notice();

            return $this->rebuilt($url);
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = $parts['host'];
        $path = $parts['path'];
        $ports = $this->knownPorts($host);

        if ($ports !== null && $this->portIsKnown($scheme, $host, $parts['port'] === null ? null : (int) $parts['port'], $ports)) {
            return $url;
        }

        $this->notice();

        $moved = $ports === null
            ? $this->onApplicationUrl($path)
            : $scheme . '://' . $host . (isset($ports[0]) ? ':' . $ports[0] : '') . $path;

        return $this->withQuery($url, $moved, (string) $parts['query']);
    }

    /** Whether a link was recently moved to the APP_URL that is still set, for Site Health to mention. */
    public function recentlyMoved(): bool
    {
        try {
            return Cache::get(self::NOTICE_KEY) === $this->applicationUrl();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The ports named for a known host, or null when this installation does not know the host.
     *
     * @return list<int>|null
     */
    private function knownPorts(string $host): ?array
    {
        $host = $this->normalizeHost($host);

        if ($host === null) {
            return null;
        }

        $known = false;
        $ports = [];

        foreach ([$this->applicationUrl(), $this->forcedRoot()] as $address) {
            $named = $address === null ? false : parse_url($address);

            if (is_array($named) && $this->normalizeHost($named['host'] ?? null) === $host) {
                $known = true;
                $ports[] = $named['port'] ?? null;
            }
        }

        foreach ($this->sitePorts($host) as $port) {
            $known = true;
            $ports[] = $port;
        }

        if (! $known && ! $this->isPageDomain($host)) {
            return null;
        }

        return array_values(array_unique(array_filter($ports, is_int(...))));
    }

    /** @param  list<int>  $ports */
    private function portIsKnown(string $scheme, string $host, ?int $port, array $ports): bool
    {
        if ($port === null || $port === SiteDomainAddressing::defaultPort($scheme)) {
            return true;
        }

        // A local site is often published on a port that no setting names, and only that computer can open it.
        return in_array($port, $ports, true)
            || $port === parse_url($this->applicationUrl(), PHP_URL_PORT)
            || $this->isLoopback($host);
    }

    private function isLoopback(string $host): bool
    {
        $host = (string) $this->normalizeHost($host);

        return $host === 'localhost' || $host === '::1' || str_ends_with($host, '.localhost')
            || (str_starts_with($host, '127.') && filter_var($host, FILTER_VALIDATE_IP) !== false);
    }

    /** The domains of panels and account pages. A panel's domain may hold a placeholder, such as {tenant}.example.com. One that is only a placeholder names no host. */
    private function isPageDomain(string $host): bool
    {
        $domains = [config('capell-admin.domain')];

        // A server that only serves public pages can run without the admin.
        foreach (app()->bound('filament') ? Filament::getPanels() : [] as $panel) {
            $domains = [...$domains, ...array_values($panel->getDomains()), $panel->getTenantDomain()];
        }

        // An application can serve its own account pages on a domain it writes in its routes.
        foreach (['password.reset', 'verification.verify'] as $page) {
            $domain = Route::getRoutes()->getByName($page)?->getDomain();
            $domains[] = is_string($domain) && ! str_contains($domain, '{') ? $domain : null;
        }

        foreach ($domains as $domain) {
            if (! is_string($domain)) {
                continue;
            }

            $domain = strtolower((string) preg_replace(['#^https?://#i', '#:\d+$#'], '', trim($domain)));
            $literal = trim((string) preg_replace('/\{[^}]*\}/', '', $domain), '.');
            if ($literal === '') {
                continue;
            }

            if ($literal !== $domain && ! str_contains($literal, '.')) {
                continue;
            }

            $labels = array_map(
                static fn (string $part): string => str_starts_with($part, '{') ? '[^.]+' : preg_quote($part, '/'),
                preg_split('/(\{[^}]*\})/', $domain, flags: PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [],
            );

            if (preg_match('/^' . implode('', $labels) . '$/D', $host) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The port of every active site domain with this host. A site that answers on any host has no
     * domain stored, so it makes no host known.
     *
     * @return list<int|null>
     */
    private function sitePorts(string $host): array
    {
        try {
            return array_values(SiteDomain::query()
                ->enabled()
                ->where('domain', $host)
                ->whereHas('site', static fn (Builder $site): Builder => $site->where('status', true))
                ->pluck('port')
                ->map(static fn (mixed $port): ?int => is_numeric($port) ? (int) $port : null)
                ->all());
        } catch (Throwable) {
            return [];
        }
    }

    /** Everything behind the host, on APP_URL. A signature stays as it is, so it is not good for the new address. */
    private function rebuilt(string $url): string
    {
        $url = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', '', $url));
        $behindHost = (string) preg_replace('~^(?:[a-z][a-z0-9+.-]*:[/\\\\]*|[/\\\\]{2,})[^/?#]*~i', '', $url);
        [$address] = explode('#', $behindHost, 2);
        [$path, $query] = [...explode('?', $address, 2), ''];

        if ($path !== '' && $path[0] !== '/') {
            $path = '/' . $path;
        }

        return $this->onApplicationUrl($path) . ($query === '' ? '' : '?' . $query);
    }

    private function onApplicationUrl(string $path): string
    {
        $base = $this->applicationUrl();
        $folder = rtrim((string) parse_url($base, PHP_URL_PATH), '/');
        $origin = $folder === '' ? $base : substr($base, 0, -strlen($folder));

        // An installation in a sub-folder already has the folder in the links it builds.
        return $origin . ($folder === '' || $path === $folder || str_starts_with($path, $folder . '/') ? $path : $folder . $path);
    }

    /**
     * The address set in code with URL::useOrigin(), when the application does that. A public page of a
     * site that answers on any address sets it from the request, so the request's own host does not count.
     */
    private function forcedRoot(): ?string
    {
        $root = (fn (): mixed => $this->forcedRoot)->call($this->urls());

        if (! is_string($root) || $root === '') {
            return null;
        }

        $host = $this->normalizeHost(parse_url($root, PHP_URL_HOST));

        return $host === $this->normalizeHost($this->urls()->getRequest()->getHost()) ? null : $root;
    }

    private function applicationUrl(): string
    {
        $url = config('app.url');
        $parts = is_string($url) ? parse_url(trim($url)) : false;

        if (! is_array($parts) || ! isset($parts['host']) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return 'http://localhost';
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;

        // A browser sends the host in lower case, and a signature covers the host.
        return $scheme . '://' . strtolower($parts['host'])
            . ($port === null || $port === SiteDomainAddressing::defaultPort($scheme) ? '' : ':' . $port)
            . rtrim($parts['path'] ?? '', '/');
    }

    /** A signature covers the whole address, so a moved link is signed again when the first signature was good. */
    private function withQuery(string $from, string $to, string $query): string
    {
        if ($query === '') {
            return $to;
        }

        if (! $this->urls()->hasCorrectSignature(Request::create($from))) {
            return $to . '?' . $query;
        }

        $unsigned = $to . '?' . implode('&', array_filter(
            explode('&', $query),
            static fn (string $parameter): bool => ! str_starts_with($parameter, 'signature='),
        ));
        $unsigned = rtrim($unsigned, '?');

        $keys = (fn (): mixed => ($this->keyResolver)())->call($this->urls());

        return $unsigned . (str_contains($unsigned, '?') ? '&' : '?')
            . 'signature=' . hash_hmac('sha256', $unsigned, (string) (is_array($keys) ? $keys[0] : $keys));
    }

    /** The generator that signs the application's links. Frontend gives the class name another one, without a key. */
    private function urls(): UrlGenerator
    {
        return resolve(\Illuminate\Contracts\Routing\UrlGenerator::class);
    }

    private function normalizeHost(mixed $host): ?string
    {
        try {
            return SiteDomainAddressing::normalizeHost($host);
        } catch (Throwable) {
            return null;
        }
    }

    /** Says once a day which setting to correct. It names only APP_URL. */
    private function notice(): void
    {
        try {
            $url = $this->applicationUrl();
            Cache::put(self::NOTICE_KEY, $url, now()->addDays(self::NOTICE_DAYS));

            if (Cache::add(self::NOTICE_KEY . ':logged:' . hash('sha256', $url), true, now()->addDay())) {
                Log::warning('An account email was asked for at an address this installation is not set up for, so its link leads to another one. If people cannot open the link, set APP_URL to the address they use, with its port, or add that address to a site.', ['app_url' => $url]);
            }
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
