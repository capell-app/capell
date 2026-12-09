<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardAnalyticsDataProvider;
use Capell\Admin\Enums\DashboardAnalyticsAvailabilityEnum;
use Capell\Admin\Enums\DashboardDateRangeEnum;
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
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\AttentionWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PageViewsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PopularPagesWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\RisingPagesWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\UrgentSummaryWidget;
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
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\EmptyAnalyticsDataProvider;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\RecordedVisitsAnalyticsDataProvider;
use Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures\UngatedFixtureFilamentWidget;
use Capell\Core\Models\Site;
use Capell\Marketplace\Filament\Widgets\MarketplaceCommercialWarningFilamentWidget;
use Capell\Marketplace\Filament\Widgets\MarketplacePackageOperationsAlertFilamentWidget;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire as LivewireTester;
use LogicException;
use ReflectionMethod;
use ReflectionProperty;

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
    $widgets = CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main);

    expect($widgets)->toBe([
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
    ]);
});

it('keeps the account and framework cards off the installed dashboard', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    $widgets = (new CapellDashboard)->getWidgets();

    expect($widgets)
        ->not->toContain(CapellInfoFilamentWidget::class)
        ->not->toContain(CapellAccountFilamentWidget::class)
        ->toContain(ListPagesFilamentWidget::class);

    $html = LivewireTester::test(CapellDashboard::class)->assertOk()->html();
    $factory = resolve('livewire.factory');

    expect($html)->toContain(trim(e(json_encode(['name' => $factory->resolveComponentName(ListPagesFilamentWidget::class)], JSON_THROW_ON_ERROR)), '{}'))
        ->and($html)->not->toContain(trim(e(json_encode(['name' => $factory->resolveComponentName(CapellInfoFilamentWidget::class)], JSON_THROW_ON_ERROR)), '{}'))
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
    ]);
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

it('falls back to the default widget order after pinned dashboard Filament widgets without admin order', function (): void {
    $widgets = CapellAdmin::getDashboardFilamentWidgets(DashboardEnum::Main);

    expect(array_slice($widgets, 0, 3))->toBe([
        AnalyticsOverviewFilamentWidget::class,
        AnalyticsTrendFilamentWidget::class,
        AnalyticsInsightsFilamentWidget::class,
    ])
        ->and(array_values(array_diff($widgets, [
            CapellAccountFilamentWidget::class,
            CapellInfoFilamentWidget::class,
        ])))
        ->toBe([
            AnalyticsOverviewFilamentWidget::class,
            AnalyticsTrendFilamentWidget::class,
            AnalyticsInsightsFilamentWidget::class,
            AnalyticsRecentActivityFilamentWidget::class,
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
        ]);
});

it('applies dashboard Filament widget enabled state without overriding native widget layout', function (): void {
    $settings = AdminSettings::instance();
    $settings->enabled_widgets = [
        ListPagesFilamentWidget::settingsKey() => false,
        MyWorkQueueFilamentWidget::settingsKey() => true,
    ];
    $settings->save();

    $method = new ReflectionMethod(CapellDashboard::class, 'configuredDashboardFilamentWidgets');
    $configuredWidgets = $method->invoke(new CapellDashboard, [
        ListPagesFilamentWidget::class,
        MyWorkQueueFilamentWidget::class,
    ]);

    expect($configuredWidgets)->toHaveCount(1)
        ->and($configuredWidgets[0])->toBe(MyWorkQueueFilamentWidget::class)
        ->and((new MyWorkQueueFilamentWidget)->getColumnSpan())->toBe([
            'default' => 'full',
            'lg' => 1,
        ]);

    assertOptionalDashboardFilamentWidgetsKeepNativeColumnSpan(
        [
            'Capell\\PublishingStudio\\Filament\\Widgets\\WorkspaceActivityFilamentWidget',
            'Capell\\Diagnostics\\Filament\\Widgets\\Health\\SiteHealthFilamentWidget',
        ],
        [
            'default' => 'full',
            'lg' => 1,
        ],
    );
});

it('uses a responsive dashboard layout for content-heavy widgets', function (): void {
    $dashboard = new CapellDashboard;
    $getColumns = new ReflectionMethod(CapellDashboard::class, 'getColumns');

    expect($getColumns->getDeclaringClass()->getName())->toBe(CapellDashboard::class)
        ->and($dashboard->getColumns())->toBe([
            'default' => 1,
            'lg' => 2,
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
        ])
        ->and($dashboard->getWidgetsContentComponent()->getColumnSpan())->toBe([
            'default' => 'full',
        ]);
});

it('composes performance summaries and additional dashboard panels', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    app()->singleton(DashboardAnalyticsDataProvider::class, RecordedVisitsAnalyticsDataProvider::class);
    $components = (new CapellDashboard)->getWidgetsContentComponent()->getDefaultChildComponents();
    $components = $components instanceof Schema ? $components->getComponents() : $components;
    // The work row (getting started, needs attention), the audience panels, recent activity, the page counts, then the collapsed extras.
    expect($components)->toHaveCount(5);
    $performance = $components[1];
    throw_unless($performance instanceof Section, LogicException::class);
    expect($performance->getHeading())->toBe(__('capell-admin::dashboard.performance_heading'))
        ->and(defaultDashboardRegionWidgets($performance))->toBe([
            AnalyticsOverviewFilamentWidget::class,
            AnalyticsTrendFilamentWidget::class,
            AnalyticsInsightsFilamentWidget::class,
        ]);
    $additional = $components[4];
    throw_unless($additional instanceof Section, LogicException::class);
    expect($additional->getHeading())->toBe(__('capell-admin::dashboard.region_additional'))
        ->and($additional->isCollapsed())->toBeTrue()
        ->and($performance->isCollapsible())->toBeTrue()
        ->and(defaultDashboardRegionWidgets($additional))->toContain(ListPagesFilamentWidget::class)
        ->not->toContain(AnalyticsOverviewFilamentWidget::class)->not->toContain(AnalyticsTrendFilamentWidget::class)->not->toContain(AnalyticsInsightsFilamentWidget::class);
    expect((new DashboardToolsPage)->getWidgets())->toContain(ListPagesFilamentWidget::class)
        ->not->toContain(CapellAccountFilamentWidget::class)->not->toContain(CapellInfoFilamentWidget::class);
});

it('shows one sentence that matches the analytics source instead of empty visit panels', function (DashboardAnalyticsAvailabilityEnum $availability, string $expected, array $absent): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider($availability));
    EmptyAnalyticsDataProvider::$periods = [];
    $dashboard = new CapellDashboard;
    $dashboard->filters = ['date_range' => DashboardDateRangeEnum::Last30Days->value];

    $components = $dashboard->getWidgetsContentComponent()->getDefaultChildComponents();
    $components = $components instanceof Schema ? $components->getComponents() : $components;

    $performance = $components[1];
    throw_unless($performance instanceof Section, LogicException::class);
    $children = $performance->getDefaultChildComponents();
    $children = $children instanceof Schema ? $children->getComponents() : $children;

    $sentence = $children[0] ?? null;
    throw_unless($sentence instanceof Text, LogicException::class);
    $activity = $components[2] ?? null;
    $additional = $components[4] ?? null;
    throw_unless(($activity instanceof Grid || $activity instanceof Section) && ($additional instanceof Grid || $additional instanceof Section), LogicException::class);

    expect($performance->getHeading())->toBe(__('capell-admin::dashboard.performance_heading'))
        ->and($children)->toHaveCount(1)
        ->and($sentence->getContent())->toBe(__($expected))
        ->and(EmptyAnalyticsDataProvider::$periods)->toContain(DashboardDateRangeEnum::Last30Days->value)
        ->and(EmptyAnalyticsDataProvider::$periods)->not->toContain(DashboardDateRangeEnum::ThisYear->value)
        ->and($components)->toHaveCount(5);

    foreach ($absent as $other) {
        expect($sentence->getContent())->not->toBe(__($other));
    }

    $rendered = [...defaultDashboardRegionWidgets($activity), ...defaultDashboardRegionWidgets($additional)];
    foreach ([AnalyticsOverviewFilamentWidget::class, AnalyticsTrendFilamentWidget::class, AnalyticsInsightsFilamentWidget::class] as $analyticsWidget) {
        expect($rendered)->not->toContain($analyticsWidget);
    }
})->with([
    'connected, nothing counted' => [DashboardAnalyticsAvailabilityEnum::Available, 'capell-admin::dashboard.analytics_no_visits_yet', ['capell-admin::dashboard.analytics_unavailable_description', 'capell-admin::dashboard.analytics_not_configured_description']],
    'could not load' => [DashboardAnalyticsAvailabilityEnum::Unavailable, 'capell-admin::dashboard.analytics_unavailable_description', ['capell-admin::dashboard.analytics_no_visits_yet', 'capell-admin::dashboard.analytics_not_configured_description']],
    'not configured' => [DashboardAnalyticsAvailabilityEnum::NotConfigured, 'capell-admin::dashboard.analytics_not_configured_description', ['capell-admin::dashboard.analytics_no_visits_yet', 'capell-admin::dashboard.analytics_unavailable_description']],
]);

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

    $dashboard = new DashboardToolsPage;
    $widgets = $dashboard->getWidgets();
    $additionalWidgets = $widgets;

    foreach ($marketingWidgets as $marketingWidget) {
        expect(in_array($marketingWidget, $widgets, true))->toBe($enabled)
            ->and(in_array($marketingWidget, $additionalWidgets, true))->toBe($enabled);
    }
})->with([
    'enabled contributions' => true,
    'disabled contributions' => false,
]);

/** @return list<string> */
function defaultDashboardRegionWidgets(Grid|Section $region): array
{
    $components = $region->getDefaultChildComponents();
    $components = $components instanceof Schema ? $components->getComponents() : $components;

    $widgets = [];

    foreach ($components as $component) {
        if ($component instanceof Livewire) {
            $widgets[] = $component->getComponent();

            continue;
        }

        throw_unless($component instanceof Grid, LogicException::class, 'Expected a dashboard widget or grid.');
        $widgets = [...$widgets, ...defaultDashboardRegionWidgets($component)];
    }

    return $widgets;
}

it('only passes page filters to widgets that declare the property', function (): void {
    Auth::login(test()->createUserWithRole('super_admin'));
    $dashboard = new CapellDashboard;
    $filters = new ReflectionProperty($dashboard, 'filters');
    $filters->setValue($dashboard, ['date_range' => 'today']);

    $components = $dashboard->getWidgetsSchemaComponents([
        UngatedFixtureFilamentWidget::class,
    ]);

    expect($components)->toHaveCount(1)
        ->and($components[0])->toBeInstanceOf(Livewire::class);

    assert($components[0] instanceof Livewire);

    expect($components[0]->getData())->not->toHaveKey('pageFilters');
});

it('keeps dashboard tools and customisation out of dashboard header actions', function (): void {
    Auth::login(test()->createUserWithRole('super_admin'));

    $method = new ReflectionMethod(CapellDashboard::class, 'getHeaderActions');
    /** @var array<int, Action|ActionGroup> $actions */
    $actions = $method->invoke(new CapellDashboard);

    expect(collect($actions)->contains(
        fn (Action|ActionGroup $action): bool => $action instanceof ActionGroup
            && array_intersect(array_keys($action->getFlatActions()), [
                'buildFrontend',
                'rebuildSite',
            ]) !== [],
    ))->toBeFalse()
        ->and(collect($actions)->contains(
            fn (Action|ActionGroup $action): bool => $action instanceof Action
                && $action->getName() === 'customiseDashboard',
        ))->toBeFalse();
});

/**
 * @param  list<class-string<Widget>|string>  $widgetClasses
 * @param  array<string, int|string>  $expectedColumnSpan
 */
function assertOptionalDashboardFilamentWidgetsKeepNativeColumnSpan(array $widgetClasses, array $expectedColumnSpan): void
{
    foreach ($widgetClasses as $widgetClass) {
        if (! class_exists($widgetClass)) {
            continue;
        }

        if (! is_a($widgetClass, Widget::class, true)) {
            continue;
        }

        expect((new $widgetClass)->getColumnSpan())->toBe($expectedColumnSpan);
    }
}

it('opts existing dashboards into the work-first layout only when enabled, while every dashboard keeps personal work', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    // The standard dashboard carries a person's own drafts and reviews but none of the work-first-only panels.
    config()->set('capell-admin.dashboard.work_first.enabled', false);
    expect((new CapellDashboard)->getWidgets())->toContain(PersonalDraftsWidget::class)
        ->not->toContain(UrgentSummaryWidget::class)
        ->not->toContain(AttentionWidget::class);

    config()->set('capell-admin.dashboard.work_first.enabled', true);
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
    config()->set('capell-admin.dashboard.work_first.enabled', true);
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

it('puts what needs attention first, the page counts after recent activity, and loads visible widgets on page load', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $dashboard = new CapellDashboard;
    $components = $dashboard->getWidgetsContentComponent()->getDefaultChildComponents();
    $components = $components instanceof Schema ? $components->getComponents() : $components;

    $work = $components[0];
    $overview = $components[3];
    throw_unless($work instanceof Grid && $overview instanceof Grid, LogicException::class);

    expect(defaultDashboardRegionWidgets($work))->toContain(NeedsAttentionFilamentWidget::class)
        ->and(defaultDashboardRegionWidgets($overview))->toContain(SiteStatsOverviewFilamentWidget::class);

    // A viewport-intersect widget that is never scrolled to leaves a blank bordered box, so
    // everything the visitor can see loads immediately; only the collapsed panel waits.
    $loading = new ReflectionMethod(CapellDashboard::class, 'widgetLoadingProperties');
    $defer = new ReflectionMethod(CapellDashboard::class, 'withDeferredWidgetLoading');

    expect($loading->invoke($dashboard, ListPagesFilamentWidget::class))->toBe(['lazy' => 'on-load'])
        ->and($defer->invoke($dashboard, fn (): array => $loading->invoke($dashboard, ListPagesFilamentWidget::class)))->toBe([])
        ->and($loading->invoke($dashboard, ListPagesFilamentWidget::class))->toBe(['lazy' => 'on-load']);
});
