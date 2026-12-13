<?php

declare(strict_types=1);

namespace Capell\Admin\Support;

use Capell\Admin\Concerns\HasAdminAssets;
use Capell\Admin\Concerns\HasEvents;
use Capell\Admin\Concerns\HasMigrations;
use Capell\Admin\Concerns\HasNavigation;
use Capell\Admin\Concerns\HasPaletteCommands;
use Capell\Admin\Concerns\HasWelcomeTours;
use Capell\Admin\Concerns\HasWidgets;
use Capell\Admin\Contracts\Bridges\AdminBridge;
use Capell\Admin\Contracts\Diagnostics\SiteHealthSubpage;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Data\AdminWorkspaceItemData;
use Capell\Admin\Data\Bridges\AdminBridgeContextData;
use Capell\Admin\Data\Dashboard\CapellOverviewStatData;
use Capell\Admin\Data\Dashboard\CapellOverviewStatDefinitionData;
use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Data\MarketingStudioActionData;
use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Data\UserMenu\UserMenuItemData;
use Capell\Admin\Enums\AdminSurfaceContributionType;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\DashboardRegionEnum;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Enums\ReportHomeEnum;
use Capell\Admin\Filament\Pages\AbstractExtensionPage;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\Reports\AbstractReportPage;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Activity\ActivityResourceLinkRegistry;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\Admin\Support\Bridges\AdminBridgeRegistry;
use Capell\Admin\Support\Dashboard\DashboardFilamentWidgetRegistry;
use Capell\Admin\Support\Dashboard\OverviewStatRegistry;
use Capell\Admin\Support\Extensions\ExtensionManagementSurfaceRegistry;
use Capell\Admin\Support\Extensions\ExtensionPageRegistry;
use Capell\Admin\Support\MarketingStudio\MarketingStudioActionRegistry;
use Capell\Admin\Support\Pages\ResourcePageViewRegistry;
use Capell\Admin\Support\Reports\ReportRegistry;
use Capell\Admin\Support\UserMenu\UserMenuItemRegistry;
use Capell\Admin\Support\Workspace\AdminWorkspaceRegistry;
use Capell\Core\Contracts\Extensions\BootsExtensionContributionReceiptContext;
use Capell\Core\Contracts\Extensions\RecordsExtensionContributionReceipt;
use Capell\Core\Enums\ExtensionContributionType;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptContext;
use Capell\Core\Support\Packages\TrustedCorePackages;
use Closure;
use Exception;
use Filament\Actions\Action;
use Filament\Clusters\Cluster;
use Filament\Pages\Page;
use Filament\Resources\Resource as FilamentResource;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use ReflectionProperty;
use RuntimeException;
use Throwable;

class CapellAdminManager
{
    use HasAdminAssets;
    use HasEvents;
    use HasMigrations;
    use HasNavigation;
    use HasPaletteCommands;
    use HasWelcomeTours;
    use HasWidgets;

    /** @var array<string, true> */
    private array $bootedAdminBridges = [];

    /**
     * Extension page classes whose native navigation has already been
     * suppressed. A page registered by more than one package (or re-registered
     * on an Octane worker that reuses this manager across requests) must not
     * pay the reflection cost twice for the same class.
     *
     * @var array<class-string<Page>, true>
     */
    private array $suppressedExtensionPageNavigation = [];

    /** @var class-string<Page> */
    private string $dashboardPage = CapellDashboard::class;

    public function __construct(
        private readonly AdminSurfaceContributionRegistry $adminSurfaceRegistry,
        private readonly ReportRegistry $reportRegistry,
        private readonly DashboardFilamentWidgetRegistry $dashboardWidgetRegistry,
        private readonly MarketingStudioActionRegistry $marketingStudioActionRegistry,
        private readonly UserMenuItemRegistry $userMenuItemRegistry,
        private readonly AdminWorkspaceRegistry $workspaceRegistry,
        private readonly OverviewStatRegistry $overviewStatRegistry,
        private readonly AdminSurfaceContributionCache $adminSurfaceCache,
    ) {}

    /** @return list<string>|list<FilamentWidgetEnum> */
    public function getWidgets(null|bool|Closure $filter = null): array
    {
        if (! CapellCore::getPackage(AdminServiceProvider::$packageName)->isInstalled()) {
            return [];
        }

        try {
            $widgets = FilamentWidgetEnum::cases();

            if ($filter === null) {
                return array_map(fn (FilamentWidgetEnum $widget): string => $widget->value, $widgets);
            }

            $dashboardSettings = resolve(AdminSettings::class);

            if (is_callable($filter)) {
                return array_values(array_filter($widgets, $filter));
            }

            return array_values(array_filter($widgets, fn (FilamentWidgetEnum $widget): bool => $dashboardSettings->isWidgetEnabled($widget->value) === $filter));
        } catch (Exception) {
            // Settings table may not exist yet during bootstrap
            // Return all widgets
            return array_map(fn (FilamentWidgetEnum $widgetEnum): string => $widgetEnum->value, FilamentWidgetEnum::cases());
        }
    }

    /**
     * Set which widgets should be enabled on the dashboard.
     *
     * @param  array<string|FilamentWidgetEnum>  $widgets
     */
    public function setEnabledWidgets(array $widgets): void
    {
        $dashboardSettings = resolve(AdminSettings::class);
        $enabledWidgets = [];

        foreach ($widgets as $widget) {
            $widgetClass = $widget instanceof FilamentWidgetEnum ? $widget->value : $widget;
            $enabledWidgets[$widgetClass] = true;
        }

        $dashboardSettings->enabled_widgets = $enabledWidgets;
        $dashboardSettings->save();
    }

    /**
     * @param  class-string<Widget>  $widgetClass
     */
    public function registerDashboardFilamentWidget(string $widgetClass, DashboardEnum ...$dashboards): void
    {
        $this->dashboardWidgetRegistry->register($widgetClass, ...$dashboards);
        $this->adminReceipt(
            ExtensionContributionType::DashboardFilamentWidget,
            'dashboard-widget:' . $widgetClass,
            $widgetClass,
        );
    }

    /**
     * @param  class-string<Widget>  $widgetClass
     */
    public function registerDashboardPanel(DashboardRegionEnum $region, string $widgetClass, DashboardEnum ...$dashboards): void
    {
        $this->dashboardWidgetRegistry->registerPanel($region, $widgetClass, ...$dashboards);
        $this->adminReceipt(
            ExtensionContributionType::DashboardFilamentWidget,
            'dashboard-panel:' . $region->value . ':' . $widgetClass,
            $widgetClass,
        );
    }

    /** @return list<class-string<Widget>> */
    public function getDashboardFilamentWidgetsByRegion(DashboardEnum $dashboard, DashboardRegionEnum $region): array
    {
        return $this->dashboardWidgetRegistry->forDashboardRegion($dashboard, $region);
    }

    public function registerMarketingStudioAction(MarketingStudioActionData $action): void
    {
        $this->marketingStudioActionRegistry->register($action);
        $this->adminReceipt(
            ExtensionContributionType::AdminActionExtender,
            'marketing-action:' . $action->key,
            $action::class,
        );
    }

    /**
     * @return array<string, list<MarketingStudioActionData>>
     */
    public function getMarketingStudioActions(): array
    {
        $this->prepareAdminRuntime();

        return $this->marketingStudioActionRegistry->groupedVisibleActions();
    }

    /**
     * Render a host Blade view in place of a Filament page's own view, in every panel or only
     * in the panel named. The page keeps its authorisation, record loading, actions and saving.
     *
     * @param  class-string  $page
     */
    public function replacePageView(string $page, string $view, ?string $panel = null): void
    {
        resolve(ResourcePageViewRegistry::class)->replace($page, $view, $panel);
    }

    public function registerUserMenuItem(
        string $key,
        string|Closure $label,
        string|Heroicon|null $icon = null,
        string|Closure|null $url = null,
        int|string|Closure|null $badge = null,
        string|Closure|null $badgeColor = null,
        bool|Closure $visible = true,
        int $sort = 100,
        ?string $group = null,
    ): void {
        $this->userMenuItemRegistry->register(new UserMenuItemData(
            key: $key,
            label: $label,
            icon: $icon,
            url: $url,
            badge: $badge,
            badgeColor: $badgeColor,
            visible: $visible,
            sort: $sort,
            group: $group,
        ));
        $this->adminReceipt(
            ExtensionContributionType::AdminActionExtender,
            'user-menu-item:' . $key,
            UserMenuItemData::class,
        );
    }

    /** @return array<string, UserMenuItemData> */
    public function getUserMenuItemDefinitions(): array
    {
        $this->prepareAdminRuntime();

        return $this->userMenuItemRegistry->definitions();
    }

    /** @return array<string, Action> */
    public function getUserMenuItems(?Authenticatable $user = null): array
    {
        $this->prepareAdminRuntime();

        $user ??= auth()->user();

        return $this->userMenuItemRegistry->resolved($user);
    }

    public function clearUserMenuItems(): void
    {
        $this->prepareAdminRuntime();

        $this->userMenuItemRegistry->clear();
    }

    public function registerWorkspace(AdminWorkspaceItemData $item): void
    {
        $this->workspaceRegistry->register($item);
        $this->adminReceipt(
            ExtensionContributionType::AdminActionExtender,
            'workspace:' . $item->key,
            $item::class,
        );
    }

    /** @return array<string, AdminWorkspaceItemData> */
    public function getWorkspaceDefinitions(): array
    {
        $this->prepareAdminRuntime();

        return $this->workspaceRegistry->definitions();
    }

    public function clearWorkspaces(): void
    {
        $this->workspaceRegistry->clear();
    }

    public function registerOverviewStat(
        string $key,
        string|Closure $label,
        int|string|Closure $value,
        string|Closure $group = 'Core',
        null|string|Closure $description = null,
        null|string|Closure $url = null,
        ?string $color = null,
        int $sort = 100,
        bool $defaultEnabled = false,
        ?string $settingsKey = null,
        null|string|Closure $settingsLabel = null,
        null|string|Closure $settingsDescription = null,
        ?DashboardWidgetSectionEnum $section = null,
    ): void {
        $this->overviewStatRegistry->register(new CapellOverviewStatDefinitionData(
            key: $key,
            label: $label,
            value: $value,
            group: $group,
            description: $description,
            url: $url,
            color: $color,
            sort: $sort,
            defaultEnabled: $defaultEnabled,
            settingsKey: $settingsKey,
            settingsLabel: $settingsLabel,
            settingsDescription: $settingsDescription,
            section: $section,
        ));
        $this->adminReceipt(
            ExtensionContributionType::OverviewStat,
            'overview-stat:' . $key,
            CapellOverviewStatDefinitionData::class,
        );
    }

    /** @return list<CapellOverviewStatData> */
    public function getOverviewStats(bool $onlyEnabled = true): array
    {
        $this->prepareAdminRuntime();

        return $this->overviewStatRegistry->resolved($onlyEnabled);
    }

    /**
     * @return list<array{key: string, label: string, group: string, description?: string|null, section?: DashboardWidgetSectionEnum}>
     */
    public function getOverviewStatSettings(): array
    {
        $this->prepareAdminRuntime();

        return $this->overviewStatRegistry->settings();
    }

    /** @return list<string> */
    public function getDefaultEnabledOverviewStatKeys(): array
    {
        $this->prepareAdminRuntime();

        return $this->overviewStatRegistry->defaultEnabledKeys();
    }

    /** @return list<string> */
    public function getOverviewStatKeys(): array
    {
        $this->prepareAdminRuntime();

        return $this->overviewStatRegistry->keys();
    }

    /** @return list<class-string<Widget>> */
    public function getDashboardFilamentWidgets(DashboardEnum $dashboard): array
    {
        $this->prepareAdminRuntime();

        return $this->dashboardWidgetRegistry->forDashboard($dashboard);
    }

    /**
     * @param  class-string<Page>  $pageClass
     */
    public function useDashboardPage(string $pageClass): void
    {
        $this->dashboardPage = $pageClass;
    }

    /**
     * @return class-string<Page>
     */
    public function getDashboardPage(): string
    {
        $this->prepareAdminRuntime();

        return $this->dashboardPage;
    }

    public function contributeToAdminSurface(AdminSurfaceContributionData $contribution): void
    {
        $this->adminSurfaceRegistry->register($contribution);
        $type = match ($contribution->type) {
            AdminSurfaceContributionType::Page => ExtensionContributionType::AdminPage,
            AdminSurfaceContributionType::Resource => ExtensionContributionType::AdminResource,
            AdminSurfaceContributionType::Widget => ExtensionContributionType::DashboardFilamentWidget,
            AdminSurfaceContributionType::PanelExtender => ExtensionContributionType::AdminActionExtender,
            AdminSurfaceContributionType::Configurator => ExtensionContributionType::Configurator,
            AdminSurfaceContributionType::SchemaExtender => ExtensionContributionType::SchemaExtender,
        };
        $this->adminReceipt($type, $contribution->key, $contribution->class);
    }

    /**
     * @param  class-string<Page>  $page
     */
    public function registerExtensionPage(string $packageName, string $page): void
    {
        $this->adminSurfaceRegistry->register(AdminSurfaceContributionData::page($page));
        $this->suppressExtensionPageNativeNavigation($page);

        resolve(ExtensionPageRegistry::class)->register($packageName, $page);
        $this->adminReceipt(
            ExtensionContributionType::AdminPage,
            'extension-page:' . $packageName . ':' . $page,
            $page,
        );
    }

    public function registerExtensionManagementSurface(ExtensionManagementSurfaceData $surface): void
    {
        resolve(ExtensionManagementSurfaceRegistry::class)->register($surface);
        $this->adminReceipt(
            ExtensionContributionType::AdminPage,
            'extension-management-surface:' . $surface->packageName . ':' . $surface->type . ':' . ($surface->settingsGroup ?? ''),
            $surface::class,
        );
    }

    public function registerReport(ReportDefinitionData $report): void
    {
        $this->reportRegistry->register($report);
        $this->adminSurfaceRegistry->register(AdminSurfaceContributionData::page($report->pageClass));
        $this->adminReceipt(
            ExtensionContributionType::AdminPage,
            'report:' . $report->key,
            $report::class,
        );
    }

    public function getReport(string $key): ?ReportDefinitionData
    {
        $this->prepareAdminRuntime();

        return $this->reportRegistry->get($key);
    }

    /** @return array<string, ReportDefinitionData> */
    public function getReports(): array
    {
        $this->prepareAdminRuntime();

        return $this->reportRegistry->all();
    }

    /**
     * The reports reached from one place (the Pages list, the health screen or Grow)
     * that the signed-in person may open, in navigation order.
     *
     * @return list<ReportDefinitionData>
     */
    public function getReportsForHome(ReportHomeEnum $home): array
    {
        $reports = array_filter(
            $this->getReports(),
            static fn (ReportDefinitionData $report): bool => $report->home === $home
                && is_subclass_of($report->pageClass, AbstractReportPage::class)
                && $report->pageClass::isListedForCurrentUser(),
        );

        usort($reports, static fn (ReportDefinitionData $a, ReportDefinitionData $b): int => [$a->navigationSort, $a->resolvedLabel()] <=> [$b->navigationSort, $b->resolvedLabel()]);

        return $reports;
    }

    /** @return list<class-string> */
    public function getReportPages(): array
    {
        $this->prepareAdminRuntime();

        return $this->reportRegistry->pageClasses();
    }

    public function getReportRegistry(): ReportRegistry
    {
        $this->prepareAdminRuntime();

        return $this->reportRegistry;
    }

    public function clearReports(): void
    {
        $this->prepareAdminRuntime();

        $this->reportRegistry->clear();
    }

    public function getAdminSurfaceRegistry(): AdminSurfaceContributionRegistry
    {
        $this->prepareAdminRuntime();

        return $this->adminSurfaceRegistry;
    }

    /**
     * @param  class-string<AdminBridge>  $bridgeClass
     */
    public function registerAdminBridge(string $packageName, string $bridgeClass): void
    {
        resolve(AdminBridgeRegistrar::class)->bridge($packageName, $bridgeClass);

        if (app()->resolved(AdminRuntimeActivator::class) && resolve(AdminRuntimeActivator::class)->isPrepared()) {
            resolve(AdminRuntimeActivator::class)->prepare();
        }
    }

    public function bootAdminBridges(string $packageName): void
    {
        $context = AdminBridgeContextData::forPackage($packageName);
        $registrar = resolve(AdminBridgeRegistrar::class);

        foreach (resolve(AdminBridgeRegistry::class)->enabledBridges($context) as $bridge) {
            $bootKey = $packageName . ':' . $bridge::class;

            if (isset($this->bootedAdminBridges[$bootKey])) {
                continue;
            }

            $receiptContext = TrustedCorePackages::contains($packageName)
                ? ExtensionContributionReceiptContext::foundation($packageName, 'admin', $bridge::class)
                : ExtensionContributionReceiptContext::forPackage($packageName, 'admin', $bridge::class);

            $registerBridge = function () use ($bridge, $registrar, $context): void {
                $bridge->register($registrar, $context);
            };

            if (app()->bound(BootsExtensionContributionReceiptContext::class)) {
                resolve(BootsExtensionContributionReceiptContext::class)->withContext($receiptContext, $registerBridge);
            } else {
                $registerBridge();
            }

            $this->bootedAdminBridges[$bootKey] = true;
        }
    }

    public function hasResource(string $group, string $name = 'default'): bool
    {
        $this->prepareAdminRuntime();

        return isset($this->adminSurfaceRegistry->resourcesForGroup($group)[$name]);
    }

    /** @return class-string|null */
    public function getResource(string $group, string $name = 'default'): ?string
    {
        $this->prepareAdminRuntime();

        return $this->adminSurfaceRegistry->resourcesForGroup($group)[$name] ?? null;
    }

    /**
     * @param  class-string<Model>  $subjectClass
     * @param  class-string<FilamentResource>|null  $resourceClass
     */
    public function registerActivityResourceLink(
        string $subjectClass,
        ?string $resourceClass = null,
        ?string $relation = null,
        ?Closure $recordResolver = null,
    ): void {
        resolve(ActivityResourceLinkRegistry::class)->register(
            subjectClass: $subjectClass,
            resourceClass: $resourceClass,
            relation: $relation,
            recordResolver: $recordResolver,
        );
        $this->adminReceipt(
            ExtensionContributionType::AdminResource,
            'activity-resource-link:' . $subjectClass . ':' . ($resourceClass ?? 'default'),
            $resourceClass ?? $subjectClass,
        );
    }

    public function clearActivityResourceLinks(): void
    {
        $this->prepareAdminRuntime();

        resolve(ActivityResourceLinkRegistry::class)->clear();
    }

    /** @return array<string, class-string> */
    public function getConfigurators(string $group): array
    {
        $this->prepareAdminRuntime();

        return $this->adminSurfaceRegistry->configuratorsForGroup($group);
    }

    public function cacheConfigurators(): void
    {
        $this->adminSurfaceCache->cache();
    }

    public function clearCachedConfigurators(): void
    {
        $this->adminSurfaceCache->clear();
    }

    public function hasCachedConfigurators(): bool
    {
        return $this->adminSurfaceCache->exists();
    }

    public function getConfiguratorCachePath(): string
    {
        return $this->adminSurfaceCache->path();
    }

    public function restoreCachedConfigurators(): void
    {
        $this->adminSurfaceCache->restore();
    }

    /**
     * @return array<string, AdminSurfaceContributionData>|array<string, array<string, AdminSurfaceContributionData>>
     */
    public function getAdminSurfaceContributions(?AdminSurfaceContributionType $type = null): array
    {
        $this->prepareAdminRuntime();

        $contributions = $this->adminSurfaceRegistry->all();

        if (! $type instanceof AdminSurfaceContributionType) {
            return $contributions;
        }

        return $contributions[$type->value] ?? [];
    }

    public function clearAdminSurfaceContributions(): void
    {
        $this->prepareAdminRuntime();

        $this->adminSurfaceRegistry->clear();
    }

    public function settings(): AdminSettings
    {
        $settingsClass = CapellCore::getPackage(AdminServiceProvider::$packageName)->setting;

        throw_if(! is_string($settingsClass) || $settingsClass === '', RuntimeException::class, 'Admin settings class is not configured.');

        return resolve($settingsClass);
    }

    private function adminReceipt(ExtensionContributionType $type, string $key, string $implementation): void
    {
        if (! app()->bound(RecordsExtensionContributionReceipt::class)) {
            return;
        }

        resolve(RecordsExtensionContributionReceipt::class)->recordContribution(
            $type,
            $key,
            $implementation,
            self::class,
            'admin',
        );
    }

    private function prepareAdminRuntime(): void
    {
        if (app()->bound(AdminRuntimeActivator::class)) {
            resolve(AdminRuntimeActivator::class)->prepare();
        }
    }

    /**
     * @param  class-string<Page>  $page
     */
    private function suppressExtensionPageNativeNavigation(string $page): void
    {
        // A cluster is the parent of its resources' navigation. Silencing it, when it does not
        // redeclare the flag, would also silence the shared flag of every other page. An
        // AbstractExtensionPage already hides itself through shouldRegisterNavigation() and
        // inherits Filament's flag, so writing it would take Reports and every other page that
        // shares the flag out of the sidebar.
        if ($page === ExtensionsPage::class
            || is_subclass_of($page, AbstractExtensionPage::class)
            || is_subclass_of($page, Cluster::class)
            || is_subclass_of($page, SiteHealthSubpage::class)
            || isset($this->suppressedExtensionPageNavigation[$page])) {
            return;
        }

        // A page inside a cluster is never in the sidebar: its navigation entry is a tab in the
        // cluster's sub-navigation, and the cluster opens its first tab. Silencing it removes the
        // tab, so a cluster whose other tabs the person cannot open shows a blank page. Writing
        // the flag of a clustered page that inherits it would also silence every page sharing it.
        if (is_subclass_of($page, Page::class) && filled($page::getCluster())) {
            return;
        }

        // A direct ReflectionProperty avoids constructing a ReflectionClass and
        // walking hasProperty()/getProperty()/isStatic() just to reach the one
        // property we need. The static property is protected, so a plain
        // "$page::$shouldRegisterNavigation = false" from outside the class is
        // not legal PHP; reflection remains required to bypass that visibility.
        // Both "property does not exist" and "property is not static" fail as
        // exceptions here (ReflectionException / TypeError respectively), which
        // the catch below turns into the same silent no-op the previous
        // hasProperty()/isStatic() guards produced.
        try {
            new ReflectionProperty($page, 'shouldRegisterNavigation')->setValue(null, false);
        } catch (Throwable) {
            return;
        }

        $this->suppressedExtensionPageNavigation[$page] = true;
    }
}
