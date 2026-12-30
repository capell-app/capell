<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard;

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsInsightsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsOverviewFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsRecentActivityFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsTrendFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\CapellAccountFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\CapellInfoFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardApprovalsTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardKpisFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardScheduledPublishingTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTopPagesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\HostLoadAttentionFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\ListPagesFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\MyWorkQueueFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\NeedsAttentionFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\PageStatusFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\RecentActivityFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\RecentlyPublishedFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\SecurityAttentionFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\SiteStatsOverviewFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\UpdateAdvisoryFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\ApprovalsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PageViewsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PopularPagesWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\RisingPagesWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionActionsFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionHealthFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionStatsOverviewFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\InstalledExtensionsFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioAdvancedFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioLaunchReadinessFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioQuickActionsFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioTimelineFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioWorkQueueFilamentWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Dashboard\Alerts\HealthDashboardAlertContributor;
use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\UngatedFixtureFilamentWidget;
use Capell\Core\Models\Site;
use Capell\Marketplace\Filament\Widgets\MarketplaceCommercialWarningFilamentWidget;
use Capell\Marketplace\Filament\Widgets\MarketplacePackageOperationsAlertFilamentWidget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Livewire;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Livewire as LivewireTester;
use LogicException;

uses(CreatesAdminUser::class);

it('registers built-in dashboard Filament widgets by default', function (): void {
    expect(CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main))
        ->toContain(CapellAccountFilamentWidget::class)
        ->toContain(CapellInfoFilamentWidget::class)
        ->not->toContain(MyWorkQueueFilamentWidget::class)
        ->not->toContain(RecentlyPublishedFilamentWidget::class)
        ->not->toContain(PageStatusFilamentWidget::class)
        ->toContain(SiteStatsOverviewFilamentWidget::class)
        ->not->toContain(UpdateAdvisoryFilamentWidget::class)
        ->toContain(RecentActivityFilamentWidget::class)
        ->toContain(ListPagesFilamentWidget::class);
});

it('registers built-in extensions dashboard Filament widgets by default', function (): void {
    expect(CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Extensions))
        ->toContain(ExtensionStatsOverviewFilamentWidget::class)
        ->toContain(ExtensionHealthFilamentWidget::class)
        ->toContain(ExtensionActionsFilamentWidget::class)
        ->toContain(InstalledExtensionsFilamentWidget::class)
        ->not->toContain(ListPagesFilamentWidget::class);
});

it('registers built-in marketing studio widgets by default', function (): void {
    expect(CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::MarketingStudio))
        ->toContain(MarketingStudioQuickActionsFilamentWidget::class)
        ->toContain(MarketingStudioWorkQueueFilamentWidget::class)
        ->toContain(MarketingStudioLaunchReadinessFilamentWidget::class)
        ->toContain(MarketingStudioTimelineFilamentWidget::class)
        ->toContain(MarketingStudioAdvancedFilamentWidget::class)
        ->not->toContain(ListPagesFilamentWidget::class);
});

it('pins only widgets that set a negative sort, then orders the rest by section and default order', function (): void {
    $expected = [
        AnalyticsOverviewFilamentWidget::class,
        AnalyticsTrendFilamentWidget::class,
        AnalyticsInsightsFilamentWidget::class,
        AnalyticsRecentActivityFilamentWidget::class,
        CapellAccountFilamentWidget::class,
        CapellInfoFilamentWidget::class,
        HostLoadAttentionFilamentWidget::class,
        SecurityAttentionFilamentWidget::class,
        NeedsAttentionFilamentWidget::class,
        ApprovalsWidget::class,
        PersonalDraftsWidget::class,
        DashboardAlertsFilamentWidget::class,
        DashboardKpisFilamentWidget::class,
        DashboardScheduledPublishingTable::class,
        DashboardApprovalsTable::class,
        DashboardRecentChangesTable::class,
        DashboardTopPagesTable::class,
        DashboardTrafficChart::class,
        ListPagesFilamentWidget::class,
        RecentActivityFilamentWidget::class,
        FirstRunChecklistFilamentWidget::class,
        SiteStatsOverviewFilamentWidget::class,
        MarketplaceCommercialWarningFilamentWidget::class,
        MarketplacePackageOperationsAlertFilamentWidget::class,
    ];

    // Another widget may join the list; these keep their order.
    expect(array_values(array_intersect(CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main), $expected)))->toBe($expected);
});

it('keeps the account and framework cards off the installed dashboard', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    $widgets = (new CapellDashboard)->getWidgets();

    expect($widgets)
        ->not->toContain(CapellInfoFilamentWidget::class)
        ->not->toContain(CapellAccountFilamentWidget::class);

    $html = LivewireTester::test(CapellDashboard::class)->assertOk()->html();
    $factory = resolve('livewire.factory');

    expect($html)->not->toContain(trim(e(json_encode(['name' => $factory->resolveComponentName(CapellInfoFilamentWidget::class)], JSON_THROW_ON_ERROR)), '{}'))
        ->and($html)->not->toContain(trim(e(json_encode(['name' => $factory->resolveComponentName(CapellAccountFilamentWidget::class)], JSON_THROW_ON_ERROR)), '{}'));
});

it('keeps auth and filament widgets above dashboard Filament widgets ordered by admin settings', function (): void {
    $settings = AdminSettings::instance();
    $settings->widget_order = [
        ListPagesFilamentWidget::settingsKey() => 1,
    ];
    $settings->save();

    $widgets = CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main);

    expect(array_slice($widgets, 0, 4))->toBe([
        AnalyticsOverviewFilamentWidget::class,
        AnalyticsTrendFilamentWidget::class,
        AnalyticsInsightsFilamentWidget::class,
        AnalyticsRecentActivityFilamentWidget::class,
    ])
        // By default the page list comes after the traffic chart.
        ->and(array_search(ListPagesFilamentWidget::class, $widgets, true))
        ->toBeLessThan((int) array_search(DashboardTrafficChart::class, $widgets, true));
});

it('filters globally registered widgets through admin settings and callbacks', function (): void {
    $settings = AdminSettings::instance();
    $settings->enabled_widgets = collect(FilamentWidgetEnum::cases())
        ->mapWithKeys(fn (FilamentWidgetEnum $widget): array => [$widget->value => false])
        ->merge([
            FilamentWidgetEnum::PageStatusFilamentWidget->value => true,
            FilamentWidgetEnum::RecentlyPublishedFilamentWidget->value => true,
        ])
        ->all();
    $settings->save();

    $enabledWidgets = CapellAdmin::getWidgets(true);
    $disabledWidgets = CapellAdmin::getWidgets(false);
    $filteredWidgets = CapellAdmin::getWidgets(
        fn (FilamentWidgetEnum $widget): bool => str_contains($widget->value, 'Dashboard\\'),
    );

    expect($enabledWidgets)->toContain(FilamentWidgetEnum::PageStatusFilamentWidget, FilamentWidgetEnum::RecentlyPublishedFilamentWidget)
        ->not->toContain(FilamentWidgetEnum::MyWorkQueueFilamentWidget)
        ->and($disabledWidgets)->toContain(FilamentWidgetEnum::MyWorkQueueFilamentWidget)
        ->not->toContain(FilamentWidgetEnum::PageStatusFilamentWidget)
        ->and($filteredWidgets)->toContain(FilamentWidgetEnum::ListPagesFilamentWidget, FilamentWidgetEnum::AccountFilamentWidget);

    CapellAdmin::setEnabledWidgets([
        FilamentWidgetEnum::PageStatusFilamentWidget,
        FilamentWidgetEnum::RecentlyPublishedFilamentWidget->value,
    ]);

    expect(AdminSettings::instance()->enabled_widgets)->toMatchArray([
        FilamentWidgetEnum::PageStatusFilamentWidget->value => true,
        FilamentWidgetEnum::RecentlyPublishedFilamentWidget->value => true,
    ]);
});

it('uses a responsive dashboard layout for content-heavy widgets', function (): void {
    $dashboard = new CapellDashboard;

    expect($dashboard->getColumns())->toBe([
        'default' => 1,
        'lg' => 2,
    ])
        ->and((new MyWorkQueueFilamentWidget)->getColumnSpan())->toBe([
            'default' => 'full',
            'lg' => 1,
        ])
        ->and((new ListPagesFilamentWidget)->getColumnSpan())->toBe([
            'default' => 'full',
        ])
        ->and((new RecentActivityFilamentWidget)->getColumnSpan())->toBe([
            'default' => 'full',
        ])
        ->and((new CapellAccountFilamentWidget)->getColumnSpan())->toBe([
            'default' => 'full',
            'lg' => 1,
        ])
        ->and((new MarketplacePackageOperationsAlertFilamentWidget)->getColumnSpan())->toBe([
            'default' => 'full',
        ])
        ->and((new UpdateAdvisoryFilamentWidget)->getColumnSpan())->toBe([
            'default' => 'full',
        ])
        ->and($dashboard->getFiltersFormContentComponent()->getColumnSpan())->toBe([
            'default' => 'full',
        ]);
});

it('retains enabled marketing contributions in the specialist tools view', function (bool $enabled): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    $marketingWidgets = [
        MarketingStudioQuickActionsFilamentWidget::class,
        MarketingStudioWorkQueueFilamentWidget::class,
        MarketingStudioLaunchReadinessFilamentWidget::class,
        MarketingStudioTimelineFilamentWidget::class,
        MarketingStudioAdvancedFilamentWidget::class,
    ];
    $settings = AdminSettings::instance();
    $settings->enabled_widgets = array_replace(
        $settings->enabled_widgets,
        array_fill_keys(array_map(fn (string $widget): string => $widget::settingsKey(), $marketingWidgets), $enabled),
    );
    $settings->save();

    $widgets = (new DashboardToolsPage)->getWidgets();

    foreach ($marketingWidgets as $marketingWidget) {
        expect(in_array($marketingWidget, $widgets, true))->toBe($enabled);
    }
})->with([
    'enabled contributions' => true,
    'disabled contributions' => false,
]);

it('only passes page filters to widgets that declare the property', function (): void {
    Auth::login(test()->createUserWithRole('super_admin'));
    $dashboard = new CapellDashboard;
    $dashboard->filters = ['date_range' => 'today'];

    $components = $dashboard->getWidgetsSchemaComponents([
        UngatedFixtureFilamentWidget::class,
    ]);

    expect($components)->toHaveCount(1)
        ->and($components[0])->toBeInstanceOf(Livewire::class);

    assert($components[0] instanceof Livewire);

    expect($components[0]->getData())->not->toHaveKey('pageFilters');
});

it('keeps dashboard tools and customisation out of dashboard header actions', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    $names = collect(LivewireTester::test(CapellDashboard::class)->instance()->getCachedHeaderActions())
        ->flatMap(fn (Action|ActionGroup $action): array => $action instanceof ActionGroup
            ? array_keys($action->getFlatActions())
            : [$action->getName()])
        ->all();

    expect($names)->toContain('editWorkFirstLayout')
        ->not->toContain('buildFrontend')
        ->not->toContain('rebuildSite')
        ->not->toContain('customiseDashboard');
});

it('gives every dashboard the work-first widgets and none of the classic panels', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    expect((new CapellDashboard)->getWidgets())->toContain(PersonalDraftsWidget::class)
        ->not->toContain(AnalyticsOverviewFilamentWidget::class)
        ->not->toContain(AnalyticsTrendFilamentWidget::class)
        ->not->toContain(MarketingStudioQuickActionsFilamentWidget::class)
        ->not->toContain(ListPagesFilamentWidget::class);

    config()->set('capell-admin.dashboard.work_first.widgets', ['your_work' => false]);
    expect((new CapellDashboard)->getWidgets())->not->toContain(PersonalDraftsWidget::class)
        ->and(PersonalDraftsWidget::canView())->toBeFalse();
});

it('stops mounted analytics reads when their class switch is disabled', function (string $widgetClass): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $widget = match ($widgetClass) {
        PageViewsWidget::class => new PageViewsWidget,
        PopularPagesWidget::class => new PopularPagesWidget,
        RisingPagesWidget::class => new RisingPagesWidget,
        default => throw new LogicException('Unsupported analytics widget fixture.'),
    };
    $component = LivewireTester::test($widgetClass);
    expect($widgetClass::canView())->toBeTrue();

    config()->set('capell-admin.dashboard.work_first.widgets', [$widgetClass => false]);
    $component->call('$refresh');
    expect($widget->data()->status)->toBe('unauthorised');
    expect($widgetClass::canView())->toBeFalse();
})->with([
    PageViewsWidget::class,
    PopularPagesWidget::class,
    RisingPagesWidget::class,
]);

it('loads the visible dashboard widgets together in one request', function (): void {
    Auth::login(test()->createUserWithRole('super_admin'));

    $components = new CapellDashboard()->getWidgetsSchemaComponents([UngatedFixtureFilamentWidget::class]);

    assert($components[0] instanceof Livewire);

    $html = LivewireTester::mount(UngatedFixtureFilamentWidget::class, $components[0]->getData());
    $snapshot = json_decode(htmlspecialchars_decode((string) Str::of($html)->match('/wire:snapshot="([^"]+)"/')), true, flags: JSON_THROW_ON_ERROR);

    expect($snapshot['memo']['lazyLoaded'] ?? null)->toBeFalse()
        ->and($snapshot['memo']['lazyIsolated'] ?? null)->toBeFalse();
});

it('fetches a panel by itself while it still has to work out what to show', function (bool $alone): void {
    Auth::login(test()->createUserWithRole('super_admin'));
    $siteId = Site::query()->orderBy('name')->value('id');
    if (! $alone) {
        Cache::flexible(HealthDashboardAlertContributor::checksCacheKey(is_numeric($siteId) ? (int) $siteId : null), [300, 3600], static fn (): array => ['failing' => 0, 'warnings' => 0, 'critical' => 0, 'total' => 1]);
    }

    $components = new CapellDashboard()->getWidgetsSchemaComponents([DashboardAlertsFilamentWidget::class]);

    assert($components[0] instanceof Livewire);

    $html = LivewireTester::mount(DashboardAlertsFilamentWidget::class, $components[0]->getData());
    $snapshot = json_decode(htmlspecialchars_decode((string) Str::of($html)->match('/wire:snapshot="([^"]+)"/')), true, flags: JSON_THROW_ON_ERROR);

    expect($snapshot['memo']['lazyLoaded'] ?? null)->toBeFalse()
        ->and($snapshot['memo']['lazyIsolated'] ?? null)->toBe($alone);
})->with(['nothing kept yet' => true, 'a kept result' => false]);
