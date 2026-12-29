<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Support\FlagIconRenderer as FlagIconRendererContract;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Data\AdminWorkspaceItemData;
use Capell\Admin\Data\MarketingStudioActionData;
use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Enums\AdminWorkspaceEnum;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\MarketingStudioSectionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\Reports\PublicRenderSafetyReport;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Support\Activity\ActivityResourceLinkRegistry;
use Capell\Admin\Support\AdminSurfaceContributionCache;
use Capell\Admin\Support\AdminSurfaceContributionRegistry;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\Admin\Support\Bridges\AdminBridgeRegistry;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\Dashboard\DashboardFilamentWidgetRegistry;
use Capell\Admin\Support\Dashboard\OverviewStatRegistry;
use Capell\Admin\Support\Extensions\ExtensionPageRegistry;
use Capell\Admin\Support\MarketingStudio\MarketingStudioActionRegistry;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Reports\ReportRegistry;
use Capell\Admin\Support\UserMenu\UserMenuItemRegistry;
use Capell\Admin\Support\UserMenu\UserMenuItemResolver;
use Capell\Admin\Support\Workspace\AdminWorkspaceRegistry;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\TestLatePage;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Container\Container;
use Illuminate\Support\HtmlString;

it('puts what a package registers through the facade into the registries the admin reads', function (): void {
    CapellAdmin::clearResolvedInstance(CapellAdminManager::class);

    expectFacadeToFillTheSharedRegistries();
});

it('owns concrete collection bindings while preserving substitutable contract overrides', function (): void {
    $ownedBindings = [
        ExtensionPageRegistry::class,
        AdminNotificationGroupRegistry::class,
        ActivityResourceLinkRegistry::class,
        AdminSurfaceContributionRegistry::class,
        AdminSurfaceContributionCache::class,
        ReportRegistry::class,
        DashboardFilamentWidgetRegistry::class,
        MarketingStudioActionRegistry::class,
        UserMenuItemRegistry::class,
        AdminWorkspaceRegistry::class,
        OverviewStatRegistry::class,
        AdminBridgeRegistry::class,
        AdminBridgeRegistrar::class,
    ];
    $sentinels = [];

    foreach ($ownedBindings as $ownedBinding) {
        $sentinels[$ownedBinding] = new stdClass;
        app()->instance($ownedBinding, $sentinels[$ownedBinding]);
    }

    $renderer = new class implements FlagIconRendererContract
    {
        public function render(?string $flag, ?string $label = null, string $style = '4x3', array $attributes = []): HtmlString
        {
            return new HtmlString('host renderer');
        }
    };
    app()->instance(FlagIconRendererContract::class, $renderer);

    $provider = app()->getProvider(AdminServiceProvider::class);
    assert($provider instanceof AdminServiceProvider);
    $provider->registeringPackage();
    CapellAdmin::clearResolvedInstance(CapellAdminManager::class);

    foreach ($ownedBindings as $ownedBinding) {
        expect(resolve($ownedBinding))
            ->not->toBe($sentinels[$ownedBinding])
            ->toBe(resolve($ownedBinding));
    }

    expectFacadeToFillTheSharedRegistries();

    expect(resolve(FlagIconRendererContract::class)->render('gb')->toHtml())->toBe('host renderer');
});

function expectFacadeToFillTheSharedRegistries(): void
{
    CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(TestLatePage::class));
    CapellAdmin::registerReport(new ReportDefinitionData('tests.report', 'Report', 'A report', 'tests/package', 'Content', PublicRenderSafetyReport::class));
    CapellAdmin::registerDashboardFilamentWidget(FilamentInfoWidget::class, DashboardEnum::MarketingStudio);
    CapellAdmin::registerMarketingStudioAction(new MarketingStudioActionData('tests.action', 'Action', '/admin/action', MarketingStudioSectionEnum::Campaigns));
    CapellAdmin::registerUserMenuItem('tests.menu', 'Menu item');
    CapellAdmin::registerWorkspace(new AdminWorkspaceItemData(key: 'tests.workspace', label: 'Tool', url: '/admin/tool', workspaces: [AdminWorkspaceEnum::All]));
    CapellAdmin::registerOverviewStat('tests.stat', 'Stat', 1);

    $marketingActions = resolve(MarketingStudioActionRegistry::class)->groupedVisibleActions()[MarketingStudioSectionEnum::Campaigns->value] ?? [];

    expect(resolve(AdminSurfaceContributionRegistry::class)->pages())->toContain(TestLatePage::class)
        ->and(resolve(ReportRegistry::class)->has('tests.report'))->toBeTrue()
        ->and(resolve(DashboardFilamentWidgetRegistry::class)->forDashboard(DashboardEnum::MarketingStudio))->toContain(FilamentInfoWidget::class)
        ->and(array_column($marketingActions, 'key'))->toContain('tests.action')
        ->and(resolve(UserMenuItemRegistry::class)->definitions())->toHaveKey('tests.menu')
        ->and(array_keys(resolve(AdminWorkspaceRegistry::class)->definitions()))->toContain('tests.workspace')
        ->and(array_column(resolve(OverviewStatRegistry::class)->resolved(false), 'key'))->toContain('tests.stat');
}

it('keeps user menu definitions singleton while scoping resolved menu items', function (): void {
    $registry = resolve(UserMenuItemRegistry::class);
    $resolver = resolve(UserMenuItemResolver::class);

    expect(resolve(UserMenuItemResolver::class))->toBe($resolver);

    Container::getInstance()->forgetScopedInstances();

    expect(resolve(UserMenuItemRegistry::class))->toBe($registry)
        ->and(resolve(UserMenuItemResolver::class))->not->toBe($resolver);
});
