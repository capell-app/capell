<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Capell\Core\Support\Patching\RootRouteEditor;
use Illuminate\Routing\ViewController;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Throwable;

final class WelcomeRouteInstaller
{
    private const string ROUTES_WEB_PATH = 'routes/web.php';

    public function canInstall(): bool
    {
        return $this->hasRootRoute();
    }

    public function hasRootRoute(): bool
    {
        $routesWebPath = $this->routesWebPath();

        if (! file_exists($routesWebPath)) {
            return false;
        }

        try {
            $content = file_get_contents($routesWebPath);

            return $content === false || new RootRouteEditor($content)->hasRootRoute();
        } catch (Throwable) {
            return true;
        }
    }

    /** Where the application shows its own page at `/`, for a person ("routes/web.php line 12"), or null when that is not certain. */
    public function applicationHomeRoute(): ?string
    {
        if (! $this->hasRootRoute()) {
            return null;
        }

        try {
            $line = new RootRouteEditor((string) file_get_contents($this->routesWebPath()))->rootRouteLine();
        } catch (Throwable) {
            $line = null;
        }

        return $line === null ? null : self::ROUTES_WEB_PATH . ' line ' . $line;
    }

    /** A nested route, a file that routes/web.php loads, or a panel or package may answer `/` before Capell does. */
    public function anotherRouteMayAnswerHome(): bool
    {
        if ($this->hasRootRoute()) {
            return true;
        }

        $route = Route::getRoutes()->getRoutesByMethod()['GET']['/'] ?? null;
        $handler = $route?->getAction('uses');

        // Laravel's welcome route, removed by this very install, is still in memory: a closure (kept as text when
        // routes are cached) or its view controller.
        return is_string($handler)
            && ! str_contains($handler, 'SerializableClosure')
            && ! str_contains($handler, ViewController::class)
            && ! str_starts_with((string) $route->getName(), 'capell-frontend.');
    }

    public function hasStockWelcomeRoute(): bool
    {
        $routesWebPath = $this->routesWebPath();

        if (! file_exists($routesWebPath)) {
            return false;
        }

        try {
            $content = file_get_contents($routesWebPath);

            return $content !== false && $this->welcomeViewIsLaravels() && new RootRouteEditor($content)->hasStockWelcomeRoute();
        } catch (Throwable) {
            return false;
        }
    }

    public function install(): bool
    {
        if (! $this->hasStockWelcomeRoute()) {
            return false;
        }

        $routesWebPath = $this->routesWebPath();
        $content = file_get_contents($routesWebPath);
        throw_if($content === false, RuntimeException::class, 'Unable to read routes/web.php.');

        $routes = new RootRouteEditor($content);
        if (! $routes->hasStockWelcomeRoute()) {
            return false;
        }

        $content = $routes->removeStockWelcomeRoutes();

        throw_if(file_put_contents($routesWebPath, $content) === false, RuntimeException::class, 'Unable to write routes/web.php.');
        $this->enableFrontendHomeRoute();

        return true;
    }

    public function disableFrontendHomeRoute(): void
    {
        $this->configureFrontendHomeRoute(register: false);
    }

    public function enableFrontendHomeRoute(): void
    {
        // Configuration runs before removal in the CLI. Keep the frontend root
        // disabled until the application root has actually been removed.
        $this->configureFrontendHomeRoute(register: ! $this->hasRootRoute());
    }

    private function configureFrontendHomeRoute(bool $register): void
    {
        $envPath = $this->envPath();

        if (! file_exists($envPath)) {
            file_put_contents($envPath, '');
        }

        $content = file_get_contents($envPath);
        throw_if($content === false, RuntimeException::class, 'Unable to read .env.');

        $value = $register ? 'true' : 'false';
        $line = 'CAPELL_FRONTEND_REGISTER_HOME_ROUTE=' . $value;

        if (preg_match('/^CAPELL_FRONTEND_REGISTER_HOME_ROUTE=.*$/m', $content) === 1) {
            $content = preg_replace('/^CAPELL_FRONTEND_REGISTER_HOME_ROUTE=.*$/m', $line, $content) ?? $content;
        } else {
            $content = rtrim($content) . (PHP_EOL . $line . PHP_EOL);
        }

        throw_if(file_put_contents($envPath, $content) === false, RuntimeException::class, 'Unable to write .env.');
    }

    /** Many people write their front page in the welcome view and leave its route as it was. Every page Laravel ships links to its docs. */
    private function welcomeViewIsLaravels(): bool
    {
        $view = resource_path('views/welcome.blade.php');

        return ! is_file($view) || str_contains((string) file_get_contents($view), 'laravel.com/docs');
    }

    private function routesWebPath(): string
    {
        return config('capell.install.welcome_routes_web_path', base_path(self::ROUTES_WEB_PATH));
    }

    private function envPath(): string
    {
        return config('capell.install.welcome_env_path', base_path('.env'));
    }
}
