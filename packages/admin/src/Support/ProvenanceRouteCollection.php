<?php

declare(strict_types=1);

namespace Capell\Admin\Support;

use Capell\Admin\Enums\TransferDownloadEnum;
use Capell\Core\Contracts\Routing\ListsRoutesAddedSoFar;
use Closure;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Override;
use ReflectionProperty;
use WeakMap;

/**
 * The router's route collection, recording on each route as it is added the {@see PanelOwnership} that
 * decides who serves it, while its action can still be inspected. The record travels with the route
 * through `route:cache`, so ownership is never reconstructed by a later scan or from a cached closure.
 */
final class ProvenanceRouteCollection extends RouteCollection implements ListsRoutesAddedSoFar
{
    /** @var array{array<string, array<string, Route>>, array<string, array<string, Route>>, array<string, Route>, array<string, Route>}|null The routes from before the place that is kept. */
    private ?array $before = null;

    /** @var (Closure(): void)|null */
    private ?Closure $complete = null;

    /** @var list<Route> Every route added since, in order. */
    private array $since = [];

    /** @var WeakMap<Route, true>|null */
    private ?WeakMap $madeLate = null;

    private bool $filling = false;

    /**
     * Make the router's uncached collection record ownership, adding its routes through it. A route already
     * recorded keeps its ownership; one added to a collection that replaced this one (Livewire's testing
     * helper swaps in its own) is recorded now, from its live action.
     */
    public static function install(Router $router): void
    {
        $registered = $router->getRoutes();
        if (! $registered instanceof RouteCollection || $registered instanceof self) {
            return;
        }

        $routes = new self;
        foreach ($registered->getRoutes() as $route) {
            $routes->add($route);
        }

        $router->setRoutes($routes);
    }

    /** @return list<Route> */
    #[Override]
    public function routesAddedSoFar(): array
    {
        $routes = array_values(parent::getRoutes());
        $late = $this->madeLate;

        return $late instanceof WeakMap ? array_values(array_filter($routes, static fn (Route $route): bool => ! isset($late[$route]))) : $routes;
    }

    /**
     * Keeps this place for routes that are made later. Until then, reading any route calls back to make them: a second
     * application, such as the one `route:cache` starts, is read while the first one answers for the container.
     *
     * @param  Closure(): void  $complete
     */
    public function holdPlace(Closure $complete): void
    {
        $this->complete = $complete;
        $this->before = [$this->routes, $this->domainRoutes, $this->allRoutes, $this->allDomainRoutes];
        $this->since = [];
    }

    /**
     * Adds the routes that waited in the place kept for them, so that the list is the one it would have been.
     *
     * @param  Closure(): void  $register
     */
    public function fillPlace(Closure $register): void
    {
        if ($this->before === null) {
            return;
        }

        $since = $this->since;
        $this->complete = null;
        [$this->routes, $this->domainRoutes, $this->allRoutes, $this->allDomainRoutes] = $this->before;
        $this->before = null;
        $this->since = [];

        $router = resolve(Router::class);
        $patterns = $router->getPatterns();
        // Whoever reads a route may be inside a group of its own, which is not where these belong.
        $groups = new ReflectionProperty(Router::class, 'groupStack');
        $open = $groups->getValue($router);
        $groups->setValue($router, []);
        $this->madeLate = new WeakMap;
        $this->filling = true;

        try {
            $register();
        } finally {
            $this->filling = false;
            $groups->setValue($router, $open);
        }

        $added = array_diff_key($router->getPatterns(), $patterns);
        foreach ($since as $route) {
            $route->where(array_diff_key($added, $route->wheres));
            resolve(InstalledPanelRuntime::class)->completeOwnership($route);
            parent::add($route);
        }

        $this->refreshNameLookups();
        $this->refreshActionLookups();
    }

    #[Override]
    public function add(Route $route): Route
    {
        TransferDownloadEnum::takeOverRegisteredRoute($route);
        resolve(InstalledPanelRuntime::class)->recordOwnership($route);

        if ($this->before !== null) {
            $this->since[] = $route;
        }

        if ($this->filling && $this->madeLate instanceof WeakMap) {
            $this->madeLate[$route] = true;
        }

        return parent::add($route);
    }

    /** @return array<int, Route> */
    #[Override]
    public function get($method = null): array
    {
        $this->complete();

        return parent::get($method);
    }

    #[Override]
    public function getByName($name): ?Route
    {
        // Every route that is made later has a name of Filament's, so a page that links to any other need not wait for
        // the admin screens to be made.
        if ($this->complete instanceof Closure && is_string($name) && ! str_starts_with($name, 'filament.')) {
            $route = parent::getByName($name);
            if ($route instanceof Route) {
                return $route;
            }
        }

        $this->complete();

        return parent::getByName($name);
    }

    #[Override]
    public function getByAction($action): ?Route
    {
        $this->complete();

        return parent::getByAction($action);
    }

    /** @return array<int, Route> */
    #[Override]
    public function getRoutes(): array
    {
        $this->complete();

        return parent::getRoutes();
    }

    /** @return array<string, array<string, Route>> */
    #[Override]
    public function getRoutesByMethod(): array
    {
        $this->complete();

        return parent::getRoutesByMethod();
    }

    /** @return array<string, Route> */
    #[Override]
    public function getRoutesByName(): array
    {
        $this->complete();

        return parent::getRoutesByName();
    }

    private function complete(): void
    {
        if ($this->complete instanceof Closure) {
            ($this->complete)();
        }
    }
}
