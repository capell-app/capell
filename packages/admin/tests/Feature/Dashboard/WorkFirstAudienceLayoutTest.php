<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Dashboard\DashboardAnalyticsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Enums\DashboardAnalyticsAvailabilityEnum;
use Capell\Admin\Enums\DashboardDateRangeEnum;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardApprovalsTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\EmptyAnalyticsDataProvider;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    test()->actingAsAdmin();
    Site::factory()->createOne();
    // A reviewer, so Needs approval is on the dashboard beside Recent changes.
    app()->instance(DashboardApprovalsDataProvider::class, new class implements DashboardApprovalsDataProvider
    {
        public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
        {
            return new DashboardApprovalsData(true, true, false, 0, 0, null, []);
        }
    });
});

/** @return list<Component> */
function audienceLayoutChildren(Component|Schema $parent, ?string $key = null): array
{
    $children = $parent instanceof Schema ? $parent->getComponents() : $parent->getDefaultChildComponents();
    if ($key !== null && $parent instanceof Component) {
        $children = $parent->getChildComponents($key);
    }

    $children = $children instanceof Schema ? $children->getComponents() : $children;

    return array_values(array_filter($children, static fn (mixed $child): bool => $child instanceof Component));
}

/** @return list<string> the widget classes directly inside a grid */
function audienceLayoutWidgets(Component $grid): array
{
    return array_values(array_map(
        static fn (LivewireComponent $widget): string => $widget->getComponent(),
        array_filter(audienceLayoutChildren($grid), static fn (Component $child): bool => $child instanceof LivewireComponent),
    ));
}

/** @return list<Component> the dashboard's top-level regions */
function audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum $availability): array
{
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider($availability));
    $dashboard = Livewire::test(CapellDashboard::class)->set('filters.date_range', DashboardDateRangeEnum::Last30Days->value)->instance();
    $content = $dashboard->getSchema('content');
    throw_unless($content instanceof Schema, LogicException::class, 'Expected the dashboard content schema.');

    return audienceLayoutChildren($content);
}

it('puts Needs approval and Recent changes side by side, half the width each on large screens', function (): void {
    $regions = audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum::Available);
    $pair = array_values(array_filter($regions, static fn (Component $region): bool => $region instanceof Grid
        && audienceLayoutWidgets($region) === [DashboardApprovalsTable::class, DashboardRecentChangesTable::class]));

    expect($pair)->toHaveCount(1)
        ->and($pair[0]->getColumns('lg'))->toBe(2)
        ->and($pair[0]->getColumns('default'))->toBe(1);
});

it('groups the audience figures in one section with the period beside its heading, and draws the chart before any visit is recorded', function (): void {
    $regions = audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum::Available);
    $sections = array_values(array_filter($regions, static fn (Component $region): bool => $region instanceof Section
        && $region->getHeading() === __('capell-admin::dashboard.audience_heading')));

    expect($sections)->toHaveCount(1);
    $section = $sections[0];
    $header = audienceLayoutChildren($section, Section::AFTER_HEADER_SCHEMA_KEY);
    $grids = array_values(array_filter(audienceLayoutChildren($section), static fn (Component $child): bool => $child instanceof Grid));

    expect($header)->toHaveCount(1)
        ->and($header[0])->toBeInstanceOf(EmbeddedSchema::class)
        ->and($grids)->toHaveCount(1)
        ->and(audienceLayoutWidgets($grids[0]))->toContain(DashboardTrafficChart::class)
        ->and(array_filter($regions, static fn (Component $region): bool => $region instanceof Text
            && $region->getContent() === __('capell-admin::dashboard.audience_heading')))->toBe([]);
});

it('draws no chart when the analytics source cannot report, so a missing source never reads as zero visits', function (DashboardAnalyticsAvailabilityEnum $availability): void {
    $regions = audienceLayoutRegions($availability);
    $audience = array_filter($regions, static fn (Component $region): bool => $region instanceof Section
        && $region->getHeading() === __('capell-admin::dashboard.audience_heading'));

    expect($audience)->toBe([]);
})->with([
    'could not load' => [DashboardAnalyticsAvailabilityEnum::Unavailable],
    'not configured' => [DashboardAnalyticsAvailabilityEnum::NotConfigured],
]);

it('names the periods without saying complete days', function (): void {
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider(DashboardAnalyticsAvailabilityEnum::Available));

    Livewire::test(CapellDashboard::class)
        ->assertSee('Last 30 days')
        ->assertDontSee('complete days')
        // The section heading says what the period changes, so the select needs no note of its own.
        ->assertDontSee('Applies to performance figures only.');
});

it('tells the person no visits were recorded on the chart itself when the period has none', function (): void {
    Livewire::test(DashboardTrafficChart::class, ['pageFilters' => ['date_range' => DashboardDateRangeEnum::Last30Days->value]])
        ->assertOk()
        ->assertSee(__('capell-admin::dashboard.traffic_no_visits'));
});
