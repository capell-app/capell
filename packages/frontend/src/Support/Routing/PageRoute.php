<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Routing;

use Capell\Frontend\Http\Controllers\PageController;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/** Tells the routes that show whichever page the path names from a route a package or the application wrote. */
final class PageRoute
{
    public static function answers(Request $request): bool
    {
        $route = $request->route();

        return ! $route instanceof Route
            || $route->isFallback
            || $route->getControllerClass() === PageController::class;
    }
}
