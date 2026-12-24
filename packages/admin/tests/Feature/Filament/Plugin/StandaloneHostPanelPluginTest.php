<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Plugin;

use Acme\HostPanel\HostPanelProvider;
use Acme\HostPanel\HostUserResource\ListHostUsers;
use Capell\Admin\Filament\Resources\Users\UserResource;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Tests\AdminTestCase;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Config\Repository;
use Livewire\Livewire;
use Override;

/**
 * The same host panel adding CapellAdminPlugin::make() without embedded(): Capell takes the panel
 * over as it always has, so the embedded tests' differences come from embedded() alone.
 */
final class StandaloneHostPanelPluginTest extends AdminTestCase
{
    public function test_the_standalone_plugin_still_brands_the_panel_and_sets_every_table_default(): void
    {
        $panel = Filament::getPanel('backoffice');
        $this->assertInstanceOf(Panel::class, $panel);

        $this->assertSame('Capell', $panel->getBrandName());
        $this->assertContains(UserResource::class, $panel->getResources());

        $this->actingAsAdmin();
        // Serving a panel page boots the panel and its plugins, as on a real request.
        $this->get('/backoffice/acme-accounts')->assertOk()
            ->assertSeeInOrder(['js/capell-admin/keep-newer-state.js', '</head>'], false);
        $hostTable = Livewire::test(ListHostUsers::class)->instance()->getTable();

        $this->assertNotNull($hostTable->getDefaultSortColumn() ?? $hostTable->getDefaultSortQuery());
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return array_values(array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class ? HostPanelProvider::class : $provider,
            parent::getPackageProviders($app),
        ));
    }

    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        HostPanelProvider::$embedded = false;
        $app->make(Repository::class)->set('capell.install.mode', 'standalone');

        parent::getEnvironmentSetUp($app);
    }
}
