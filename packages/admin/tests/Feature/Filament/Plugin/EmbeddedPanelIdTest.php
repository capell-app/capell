<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\HostPanelProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Support\PanelOwnership;
use Capell\Admin\Tests\AdminTestCase;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\BootstrapRouteRuntimeProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Iterator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;

/** Capell added to an application's own panel, whatever its id is. */
final class EmbeddedPanelIdTest extends AdminTestCase
{
    protected function tearDown(): void
    {
        HostPanelProvider::$id = 'backoffice';
        parent::tearDown();
    }

    /** @return Iterator<string, array{string}> */
    public static function panelIds(): Iterator
    {
        yield 'a name' => ['backoffice'];
        yield 'a number' => ['2026'];
    }

    /** A package registers its admin routes while the panel Capell is being added to is still built. */
    #[DataProvider('panelIds')]
    public function test_a_route_registered_while_the_panel_is_built_belongs_to_it(string $id): void
    {
        $this->assertSame($id, AdminPanelEntrypoint::panel());
        $route = collect(Route::getRoutes()->getRoutes())->first(static fn (RoutingRoute $route): bool => $route->getName() === 'early-package.screen');
        $this->assertInstanceOf(RoutingRoute::class, $route);
        $this->assertSame($id, PanelOwnership::of($route)?->panel);
        $this->assertSame([], resolve(InstalledPanelRuntime::class)->refusedRoutes());

        $this->get('/admin/early-package')->assertRedirect('/backoffice/login');
        $this->actingAsAdmin()->get('/admin/early-package')->assertOk()->assertSee('Early package screen');
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [...array_values(array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class ? HostPanelProvider::class : $provider,
            parent::getPackageProviders($app),
        )), BootstrapRouteRuntimeProvider::class];
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        HostPanelProvider::$embedded = true;
        HostPanelProvider::$id = (string) ($this->providedData()[0] ?? 'backoffice');
        $app->make(Repository::class)->set('capell.install.mode', 'embedded');

        parent::getEnvironmentSetUp($app);
    }
}
