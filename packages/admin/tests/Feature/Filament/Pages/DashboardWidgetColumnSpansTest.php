<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\AnalyticsDashboard;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioAdvancedFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioLaunchReadinessFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioQuickActionsFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioTimelineFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioWorkQueueFilamentWidget;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;

uses(CreatesAdminUser::class);

/**
 * A widget asking for more columns than the dashboard grid has at a breakpoint
 * makes the browser add implicit tracks, which squeezes every other widget on
 * that row to a sliver.
 *
 * @param  array<string, int|string|null>  $values
 */
function dashboardSpanAt(array $values, string $breakpoint): int|string|null
{
    $resolved = null;

    foreach (['default', 'sm', 'md', 'lg', 'xl', '2xl'] as $candidate) {
        if (($values[$candidate] ?? null) !== null) {
            $resolved = $values[$candidate];
        }

        if ($candidate === $breakpoint) {
            break;
        }
    }

    return $resolved;
}

it('keeps every widget a non-home dashboard renders inside its grid columns', function (string $page): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    /** @var CapellDashboard $dashboard */
    $dashboard = new $page;
    $columns = $dashboard->getColumns();
    $widgets = array_map(
        fn (string|WidgetConfiguration $widget): string => $widget instanceof WidgetConfiguration ? $widget->widget : $widget,
        $dashboard->getWidgets(),
    );

    if ($page === DashboardToolsPage::class) {
        expect($widgets)->toContain(
            MarketingStudioQuickActionsFilamentWidget::class,
            MarketingStudioWorkQueueFilamentWidget::class,
            MarketingStudioLaunchReadinessFilamentWidget::class,
            MarketingStudioTimelineFilamentWidget::class,
            MarketingStudioAdvancedFilamentWidget::class,
        );
    }

    expect($widgets)->not->toBeEmpty();

    $overflows = [];
    foreach ($widgets as $widgetClass) {
        /** @var Widget $widget */
        $widget = new $widgetClass;
        $span = $widget->getColumnSpan();
        // Filament reads a bare span as the large-screen span.
        $span = is_array($span) ? $span : ['lg' => $span];

        foreach (array_keys($span) as $key) {
            if (! in_array($key, ['default', 'sm', 'md', 'lg', 'xl', '2xl'], true)) {
                $overflows[] = sprintf('%s uses breakpoint %s, which this grid does not define', $widgetClass, $key);
            }
        }

        foreach (['default', 'sm', 'md', 'lg', 'xl', '2xl'] as $breakpoint) {
            $value = dashboardSpanAt($span, $breakpoint);
            $available = (int) (dashboardSpanAt($columns, $breakpoint) ?? 1);

            if (is_numeric($value) && (int) $value > $available) {
                $overflows[] = sprintf('%s spans %d of %d columns at %s', $widgetClass, (int) $value, $available, $breakpoint);
            }
        }
    }

    expect($overflows)->toBe([]);
})->with([
    'dashboard tools' => DashboardToolsPage::class,
    'analytics' => AnalyticsDashboard::class,
]);
