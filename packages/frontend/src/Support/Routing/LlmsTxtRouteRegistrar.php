<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Routing;

use Capell\Core\Support\Routing\RoutesSoFar;
use Capell\Frontend\Http\Controllers\LlmsTxtController;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * Registers the free baseline llms.txt and llms-full.txt only where nothing owns the path
 * yet, so a host application's route or a package's richer version (such as the SEO
 * Suite's) keeps it. Laravel keys routes by method and URI, so registering unconditionally
 * would silently replace theirs.
 */
final class LlmsTxtRouteRegistrar
{
    public const array ROUTES = ['llms.txt' => 'llms-txt', 'llms-full.txt' => 'llms-full-txt'];

    public static function register(): void
    {
        $routes = Route::getRoutes();

        foreach (self::ROUTES as $uri => $name) {
            $claimed = collect(RoutesSoFar::of($routes))->contains(
                static fn (RoutingRoute $route): bool => $route->uri() === $uri && in_array('GET', $route->methods(), true),
            );

            if ($claimed) {
                continue;
            }

            Route::get($uri, LlmsTxtController::class)
                ->middleware(['web', 'frontend.resolve', 'throttle:60,1'])
                ->name('capell-frontend.' . $name);
        }

        $routes->refreshNameLookups();
    }
}
