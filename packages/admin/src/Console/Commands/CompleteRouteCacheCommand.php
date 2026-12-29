<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands;

use Capell\Admin\Exceptions\IncompleteRouteCacheException;
use Capell\Admin\Support\ProvenanceRouteCollection;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\RouteCacheCommand;
use Illuminate\Routing\AbstractRouteCollection;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Override;

/**
 * Laravel's `route:cache`, which saves no list that lacks a route of the site. The panels are made late in the
 * application it reads, so that list is held against one from an application that makes them at its start.
 */
final class CompleteRouteCacheCommand extends RouteCacheCommand
{
    #[Override]
    protected function getFreshApplicationRoutes(): AbstractRouteCollection
    {
        $routes = parent::getFreshApplicationRoutes();

        if ($routes instanceof ProvenanceRouteCollection && $routes->waitsForPanels()) {
            $expected = $this->addresses($this->routesWithPanelsFromTheStart());
            $missing = array_values(array_diff_key($expected, $this->addresses($routes)));

            if ($missing !== []) {
                // Thrown, because `optimize` hides what this command prints and goes on after an ordinary failure.
                throw IncompleteRouteCacheException::missing($missing);
            }
        }

        return $routes;
    }

    private function routesWithPanelsFromTheStart(): RouteCollectionInterface
    {
        /** @var Application $app */
        $app = require $this->laravel->bootstrapPath('app.php');
        // Set when every provider has registered, so that a saved configuration does not hide it.
        $app->booting(static fn () => $app->make(Repository::class)->set('capell-admin.panel.build_in_every_command', true));

        try {
            $app->make(Kernel::class)->bootstrap();

            return $app->make(Router::class)->getRoutes();
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->laravel);
            Container::setInstance($this->laravel);
        }
    }

    /** @return array<string, string> What each route answers, with its name if it has one of its own. */
    private function addresses(RouteCollectionInterface $routes): array
    {
        $addresses = [];
        foreach ($routes->getRoutes() as $route) {
            /** @var Route $route */
            $address = implode('|', $route->methods()) . ' ' . $route->getDomain() . '/' . ltrim($route->uri(), '/');
            $addresses[$address] = $route->getName() ?? $address;
        }

        return $addresses;
    }
}
