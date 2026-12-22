<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Filament\Plugin;

use Capell\Admin\Support\AdminRouteProvenance;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Packages\RegistersInstalledRuntime;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Override;

/** An installed package that registers an admin route as its runtime starts, as Layout Builder does. */
final class BootstrapRouteRuntimeProvider extends ServiceProvider
{
    use RegistersInstalledRuntime;

    #[Override]
    public function register(): void
    {
        CapellCore::registerPackage('test/bootstrap-route');
        CapellCore::forcePackageInstalled('test/bootstrap-route', true);
        $this->registerInstalledRuntime('test/bootstrap-route', 'admin');
    }

    protected function bootInstalledRuntime(): void
    {
        AdminRouteProvenance::entrypoint(static fn (): RoutingRoute => Route::get('early-package', static fn (): string => 'Early package screen')
            ->middleware(['web', Authenticate::class])
            ->name('early-package.screen'));
    }
}
