<?php

declare(strict_types=1);

namespace Capell\Frontend\Http\Middleware;

use Capell\Core\Support\Url\PageUrlSpelling;
use Capell\Frontend\Support\Routing\PageRoute;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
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

        if ($own === $path
            || ! in_array($request->getMethod(), [Request::METHOD_GET, Request::METHOD_HEAD], true)
            || config('capell-frontend.redirect_extra_slashes', true) !== true
            || $this->slashesBelongToTheRoute($request)) {
            return $next($request);
        }

        // A path only, with one slash in front: no site is matched yet, so the host of the request is not repeated.
        $target = str_replace('\\', '%5C', PageUrlSpelling::singleSlashes($request->getBaseUrl() . $own));
        // As sent: Laravel's own query string is sorted, and drops repeated keys.
        $query = (string) $request->server->get('QUERY_STRING', '');

        return new RedirectResponse(
            $query === '' ? $target : $target . '?' . $query,
            Response::HTTP_MOVED_PERMANENTLY,
            ['Cache-Control' => 'private, max-age=' . self::MAX_AGE],
        );
    }

    /** A route of a package or the application may read doubled slashes as part of a value, such as an address in its path. */
    private function slashesBelongToTheRoute(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route
            && ! PageRoute::answers($request)
            && array_any($route->originalParameters(), static fn (mixed $value): bool => is_string($value) && str_contains($value, '//'));
    }
}
