<?php

declare(strict_types=1);

namespace Capell\Frontend\Http\Middleware;

use Capell\Core\Support\Url\PageUrlSpelling;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Moves a path with doubled slashes, or a slash at its end, to the same path
 * without them, so each page has one address for search engines and stored
 * copies. It runs before stored pages are read.
 */
final class RedirectExtraSlashes
{
    /** The same limit as other moves Core works out itself, so a browser does not keep one for ever. */
    private const int MAX_AGE = 3600;

    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->getPathInfo();
        $own = PageUrlSpelling::singleSlashes($path);

        if ($own === $path || ! in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_HEAD], true)) {
            return $next($request);
        }

        // Scheme and host are written out, so a path that starts with two slashes cannot name another host.
        $target = $request->getSchemeAndHttpHost() . $request->getBaseUrl() . $own;
        // As sent: Laravel's own query string is sorted, and drops repeated keys.
        $query = (string) $request->server->get('QUERY_STRING', '');

        return new RedirectResponse(
            $query === '' ? $target : $target . '?' . $query,
            Response::HTTP_MOVED_PERMANENTLY,
            ['Cache-Control' => 'public, max-age=' . self::MAX_AGE],
        );
    }
}
