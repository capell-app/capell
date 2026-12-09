<?php

declare(strict_types=1);

use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\DashboardRegionEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\DashboardToolsPage;
use Capell\Admin\Filament\Widgets\Dashboard\CapellAccountFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\CapellInfoFilamentWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\ActivityCompositionWidget;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\AudienceCompositionWidget;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\CompositionDashboard;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\HiddenCompositionWidget;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\OverviewCompositionWidget;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\SetupCompositionWidget;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\VisibleCompositionWidget;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Widgets\AccountWidget;

uses(CreatesAdminUser::class);

it('omits regions whose widgets cannot be viewed', function (): void {
    $dashboard = new CompositionDashboard;
    $dashboard->widgets = [HiddenCompositionWidget::class];

    expect(compositionChildren($dashboard->getWidgetsContentComponent()))->toHaveCount(1);
    $fallback = compositionChild($dashboard->getWidgetsContentComponent(), 0, Section::class);
    expect($fallback)->toBeInstanceOf(Section::class)
        ->and($fallback->getHeading())->toBe(__('capell-admin::dashboard.empty_heading'));
});

it('retains configured extension widgets and their properties', function (): void {
    $dashboard = new CompositionDashboard;
    $dashboard->widgets = [VisibleCompositionWidget::make(['example' => 'retained'])];
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Pulse, VisibleCompositionWidget::class, DashboardEnum::NotInstalled);

    $regions = compositionChildren($dashboard->getWidgetsContentComponent());
    expect($regions)->toHaveCount(1)->and($regions[0])->toBeInstanceOf(Section::class);
    $pulse = compositionChild($regions[0], 0, Grid::class);
    $widgets = compositionChildren($pulse);
    expect($widgets)->toHaveCount(1)->and(compositionChild($pulse, 0, Livewire::class)->getData()['example'])->toBe('retained');
});

it('expands the remaining lead panel when its neighbour is hidden', function (): void {
    $dashboard = new CompositionDashboard;
    $dashboard->widgets = [VisibleCompositionWidget::class, HiddenCompositionWidget::class];
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Trends, VisibleCompositionWidget::class, DashboardEnum::NotInstalled);
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Insights, HiddenCompositionWidget::class, DashboardEnum::NotInstalled);

    $regions = compositionChildren($dashboard->getWidgetsContentComponent());
    expect($regions)->toHaveCount(1)->and($regions[0])->toBeInstanceOf(Section::class)
        ->and(compositionChild($regions[0], 0, Grid::class)->getColumns())->toMatchArray(['lg' => 1]);
});

it('retains additional contributions in the overview and specialist tools view', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    CapellAdmin::registerDashboardFilamentWidget(VisibleCompositionWidget::class, DashboardEnum::Main);
    CapellAdmin::registerDashboardFilamentWidget(AccountWidget::class, DashboardEnum::Main);

    expect((new DashboardToolsPage)->getWidgets())->toContain(VisibleCompositionWidget::class)->not->toContain(AccountWidget::class);
    $dashboard = new CompositionDashboard;
    $dashboard->widgets = [VisibleCompositionWidget::class];

    $additional = compositionChild($dashboard->getWidgetsContentComponent(), 0, Section::class);
    $grid = compositionChild($additional, 0, Grid::class);
    expect($additional->getHeading())->toBe(__('capell-admin::dashboard.region_additional'))
        ->and($grid->getColumns())->toMatchArray($dashboard->getColumns())
        ->and(compositionChildren($grid))->toHaveCount(1)
        ->and(compositionChild($grid, 0, Livewire::class)->getComponent())->toBe(VisibleCompositionWidget::class);
});

it('leaves the account and framework cards off the dashboard even when they are configured', function (bool $withFrameworkCard): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $dashboard = new CompositionDashboard;
    $dashboard->widgets = $withFrameworkCard
        ? [CapellAccountFilamentWidget::class, CapellInfoFilamentWidget::class]
        : [CapellAccountFilamentWidget::class];
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Pulse, CapellAccountFilamentWidget::class, DashboardEnum::Main);

    $rendered = [];
    $walk = function (mixed $node) use (&$walk, &$rendered): void {
        if ($node instanceof Livewire) {
            $rendered[] = $node->getComponent();

            return;
        }

        if ($node instanceof Component) {
            $children = $node->getDefaultChildComponents();
            foreach ($children instanceof Schema ? $children->getComponents() : $children as $child) {
                $walk($child);
            }
        }
    };
    foreach ($dashboard->content(Schema::make($dashboard))->getComponents() as $component) {
        $walk($component);
    }

    expect($rendered)->not->toContain(CapellAccountFilamentWidget::class)
        ->and($rendered)->not->toContain(CapellInfoFilamentWidget::class)
        ->and(compositionChild($dashboard->getWidgetsContentComponent(), 0, Section::class)->getHeading())->toBe(__('capell-admin::dashboard.empty_heading'));
})->with([
    'both cards' => true,
    'account card only' => false,
]);

it('keeps configured lead panels distinct within the two column overview', function (): void {
    $dashboard = new CompositionDashboard;
    $dashboard->widgets = [
        VisibleCompositionWidget::make(['example' => 'first']),
        VisibleCompositionWidget::make(['example' => 'second']),
    ];
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Trends, VisibleCompositionWidget::class, DashboardEnum::NotInstalled);
    $performance = compositionChild($dashboard->getWidgetsContentComponent(), 0, Section::class);
    $lead = compositionChild($performance, 0, Grid::class);
    $panels = compositionChildren($lead);
    $first = compositionChild($panels[0], 0, Livewire::class);
    $second = compositionChild($panels[1], 0, Livewire::class);

    expect($lead->getColumns())->toMatchArray(['lg' => 2])
        ->and($first->getKey(isAbsolute: false))->not->toBe($second->getKey(isAbsolute: false))
        ->and($first->getData()['example'])->toBe('first')
        ->and($second->getData()['example'])->toBe('second');
});

it('respects role report visibility in the dashboard reports menu', function (): void {
    $actor = test()->createUserWithRole('super_admin');
    test()->actingAs($actor);
    $settings = AdminSettings::instance();
    $roleNames = $actor->getRoleNames();
    $reportVisibility = $settings->enabled_reports_by_role;
    foreach ($roleNames as $roleName) {
        $reportVisibility[$roleName]['core.public_render_safety'] = false;
    }

    $settings->enabled_reports_by_role = $reportVisibility;
    $settings->save();

    $actions = (new CompositionDashboard)->headerActionsForTest();
    $groups = array_values(array_filter($actions, fn (mixed $action): bool => $action instanceof ActionGroup));

    expect($groups)->toHaveCount(1)
        ->and(array_keys($groups[0]->getFlatActions()))->toContain('siteHealth')
        ->not->toContain('report_core.public_render_safety');
});

it('leads with what needs someone, then the audience chart and recent activity, before the page counts', function (): void {
    $dashboard = new CompositionDashboard;
    $dashboard->widgets = [OverviewCompositionWidget::class, SetupCompositionWidget::class, AudienceCompositionWidget::class, ActivityCompositionWidget::class];
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Overview, OverviewCompositionWidget::class, DashboardEnum::NotInstalled);
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Setup, SetupCompositionWidget::class, DashboardEnum::NotInstalled);
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Trends, AudienceCompositionWidget::class, DashboardEnum::NotInstalled);
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Activity, ActivityCompositionWidget::class, DashboardEnum::NotInstalled);

    $order = array_map(compositionWidgetsIn(...), compositionChildren($dashboard->getWidgetsContentComponent()));

    expect($order)->toBe([
        [SetupCompositionWidget::class],
        [AudienceCompositionWidget::class],
        [ActivityCompositionWidget::class],
        [OverviewCompositionWidget::class],
    ]);
});

/** @return list<string> */
function compositionWidgetsIn(Component $component): array
{
    if ($component instanceof Livewire) {
        return [$component->getComponent()];
    }

    return array_merge(...array_map(compositionWidgetsIn(...), compositionChildren($component)));
}

/**
 * @template T of Component
 *
 * @param  class-string<T>  $type
 * @return T
 */
function compositionChild(Component $parent, int $index, string $type): Component
{
    $child = compositionChildren($parent)[$index] ?? null;
    throw_unless($child instanceof $type, LogicException::class, 'Unexpected dashboard component type.');

    return $child;
}

/** @return list<Component> */
function compositionChildren(Component $component): array
{
    $children = $component->getDefaultChildComponents();
    if ($children instanceof Schema) {
        $children = $children->getComponents();
    }

    return array_values(array_map(function (mixed $child): Component {
        throw_unless($child instanceof Component, LogicException::class, 'Expected a dashboard schema component.');

        return $child;
    }, $children));
}
