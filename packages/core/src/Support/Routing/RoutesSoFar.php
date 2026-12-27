<?php

declare(strict_types=1);

namespace Capell\Core\Support\Routing;

use Capell\Core\Contracts\Routing\ListsRoutesAddedSoFar;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollectionInterface;

/**
 * The routes for code that runs while every command starts and looks for a route no admin panel has. Reading the
 * collection itself makes the panels, which costs a command tens of megabytes. Anything else reads the collection.
 */
final class RoutesSoFar
{
    /** @return list<Route> */
    public static function of(RouteCollectionInterface $routes): array
    {
        return $routes instanceof ListsRoutesAddedSoFar ? $routes->routesAddedSoFar() : array_values($routes->getRoutes());
    }
}
