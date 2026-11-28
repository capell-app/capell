<?php

declare(strict_types=1);

namespace Capell\Tests\Fixtures\RuntimeRole;

use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Support\Runtime\RuntimeRoleBootstrap;
use Capell\Core\Support\Runtime\RuntimeRoleCachePaths;
use Capell\Core\Support\Runtime\RuntimeRolePackageManifest;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;
use Override;
use RuntimeException;

final class RuntimeRoleOrderingProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        throw_unless($this->app instanceof Application, RuntimeException::class, 'Runtime role fixture did not receive a Laravel application.');

        $paths = $this->app->make(RuntimeRoleCachePaths::class);
        $role = $this->app->make(RuntimeRoleResolver::class)->role();

        // A named staging build moves only the configuration and route caches.
        $staging = Env::get(RuntimeRoleBootstrap::CACHE_STAGING_VARIABLE);
        $staged = is_string($staging) && $staging !== '' && $role !== RuntimeRole::Combined
            && $this->app->getCachedConfigPath() === $paths->stagedConfig($role, $staging);

        throw_if($this->app->getCachedConfigPath() !== ($staged ? $paths->stagedConfig($role, $staging) : $paths->config($role))
        || $this->app->getCachedPackagesPath() !== $paths->packages($role)
        || $this->app->getCachedServicesPath() !== $paths->services($role)
        || $this->app->getCachedRoutesPath() !== ($staged ? $paths->stagedRoutes($role, $staging) : $paths->routes($role))
        || $this->app->getCachedEventsPath() !== $paths->events($role), RuntimeException::class, 'Runtime role cache paths were configured after provider registration.');

        throw_unless($this->app->make(PackageManifest::class) instanceof RuntimeRolePackageManifest, RuntimeException::class, 'Runtime role package manifest was configured after provider registration.');

        // @phpstan-ignore-next-line deadCode.unreachable (The package manifest binding is supplied dynamically by the runtime-role bootstrap, so the throw_unless above is not always taken.)
        $this->app->instance('runtime-role.fixture.ordering', true);
    }
}
