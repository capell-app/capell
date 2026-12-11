<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Dashboard\DashboardAnalyticsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Data\Dashboard\DashboardApprovalItemData;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Enums\DashboardAnalyticsAvailabilityEnum;
use Capell\Admin\Enums\DashboardDateRangeEnum;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardApprovalsTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardScheduledPublishingTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\EmptyAnalyticsDataProvider;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    // Empty lists are left out, so give Recent changes a page and the reviewer one page waiting.
    Page::factory()->createOne(['site_id' => $site->id]);
    app()->instance(DashboardApprovalsDataProvider::class, new class implements DashboardApprovalsDataProvider
    {
        public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
        {
            return new DashboardApprovalsData(true, true, false, 1, 0, null, [new DashboardApprovalItemData(1, 1, 'Site', 'Waiting page', 'Editor', null, null, 'https://example.test/review')]);
        }
    });
    // No role starts with the traffic chart, so this person has added it.
    resolve(AdminWorkspacePreferenceStore::class)->saveDashboardPreferences(test()->authenticatedUser(), true, [
        DashboardAlertsFilamentWidget::class, PersonalDraftsWidget::class, DashboardApprovalsTable::class, DashboardScheduledPublishingTable::class, DashboardRecentChangesTable::class, DashboardTrafficChart::class,
    ], [], []);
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
function audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum $availability, bool $collecting = true, ?int $siteId = null): array
{
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider($availability, $collecting));
    // The work-first dashboard reads its site from the header switcher.
    session()->put('capell.current_site_id', $siteId ?? 0);
    $dashboard = Livewire::test(CapellDashboard::class)
        ->set('filters.date_range', DashboardDateRangeEnum::Last30Days->value)
        ->set('filters.site_id', $siteId)
        ->instance();
    $content = $dashboard->getSchema('content');
    throw_unless($content instanceof Schema, LogicException::class, 'Expected the dashboard content schema.');

    return audienceLayoutChildren($content);
}

it('gives Recent changes a full-width row of its own, so its columns are not squeezed beside another list', function (): void {
    $regions = audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum::Available);
    $grids = array_values(array_filter($regions, static fn (Component $region): bool => $region instanceof Grid));
    $recent = array_values(array_filter($grids, static fn (Grid $grid): bool => in_array(DashboardRecentChangesTable::class, audienceLayoutWidgets($grid), true)));
    $approvals = array_values(array_filter($grids, static fn (Grid $grid): bool => in_array(DashboardApprovalsTable::class, audienceLayoutWidgets($grid), true)));

    expect($recent)->toHaveCount(1)
        ->and(audienceLayoutWidgets($recent[0]))->toBe([DashboardRecentChangesTable::class])
        ->and($recent[0]->getColumns('lg'))->toBe(1)
        ->and($approvals)->toHaveCount(1)
        ->and($approvals[0])->not->toBe($recent[0]);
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
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider(DashboardAnalyticsAvailabilityEnum::Available, collecting: true));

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

/** @param list<Component> $regions */
function audienceLayoutSection(array $regions): ?Section
{
    $sections = array_values(array_filter($regions, static fn (Component $region): bool => $region instanceof Section
        && $region->getHeading() === __('capell-admin::dashboard.audience_heading')));

    return $sections[0] ?? null;
}

it('says page view collection is switched off instead of drawing a flat line of no visits', function (): void {
    $section = audienceLayoutSection(audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum::Available, collecting: false));

    throw_unless($section instanceof Section, LogicException::class, 'Expected the audience section.');
    $children = audienceLayoutChildren($section);
    $notice = $children[0] ?? null;

    expect($children)->toHaveCount(1);
    throw_unless($notice instanceof Text, LogicException::class, 'Expected the collection notice.');
    expect($notice->getContent())->toBe(__('capell-admin::dashboard.work_first_analytics_disconnected'));
});

it('still draws the chart with collection switched off when the period has views recorded before it was switched off', function (): void {
    $site = Site::query()->firstOrFail();
    ActivityBucket::query()->create(['site_id' => $site->id, 'language' => $site->language->code, 'subject_type' => ActivityBucketSubjectEnum::PageView, 'subject_key' => 'collection-off-fixture', 'bucket_started_at' => CarbonImmutable::yesterday('UTC')->addHour(), 'count' => 3]);

    $section = audienceLayoutSection(audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum::Available, collecting: false));

    throw_unless($section instanceof Section, LogicException::class, 'Expected the audience section.');
    $grids = array_values(array_filter(audienceLayoutChildren($section), static fn (Component $child): bool => $child instanceof Grid));
    expect($grids)->toHaveCount(1)->and(audienceLayoutWidgets($grids[0]))->toContain(DashboardTrafficChart::class);
});

it('draws no chart for a selected site whose analytics the person cannot read', function (): void {
    $registrar = resolve(PermissionRegistrar::class);
    $oldRole = config('capell.roles.administrator');
    config(['permission.teams' => true, 'capell.roles.administrator' => 'audience-layout-admin']);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
    try {
        $readable = Site::factory()->createOne();
        $hidden = Site::factory()->createOne();
        $admin = Role::query()->firstOrCreate(['name' => 'audience-layout-admin', 'guard_name' => 'web']);
        $editor = Role::query()->firstOrCreate(['name' => 'audience-layout-editor', 'guard_name' => 'web']);
        foreach (['ViewAny:Page', 'View:Page', 'page_Dashboard'] as $ability) {
            $permission = Permission::findOrCreate($ability, 'web');
            $admin->givePermissionTo($permission);
            $editor->givePermissionTo($permission);
        }

        $actor = new RealSiteScopedAdminResourceUser;
        $actor->forceFill(['name' => 'Mixed site roles', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')])->save();
        $actor->refresh();
        $actor->assignRoleForSite($readable, $admin);
        $actor->assignRoleForSite($hidden, $editor);
        $registrar->setPermissionsTeamId($readable->id);
        test()->actingAs($actor);
        foreach ([true, false] as $allSites) {
            resolve(AdminWorkspacePreferenceStore::class)->saveDashboardPreferences($actor, $allSites, [PersonalDraftsWidget::class, DashboardRecentChangesTable::class, DashboardTrafficChart::class], [], []);
        }

        expect(audienceLayoutSection(audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum::Available, siteId: $hidden->id)))->toBeNull();

        $section = audienceLayoutSection(audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum::Available, siteId: $readable->id));
        throw_unless($section instanceof Section, LogicException::class, 'Expected the audience section for the readable site.');
        $grids = array_values(array_filter(audienceLayoutChildren($section), static fn (Component $child): bool => $child instanceof Grid));
        expect($grids)->toHaveCount(1)->and(audienceLayoutWidgets($grids[0]))->toContain(DashboardTrafficChart::class);
    } finally {
        auth()->logout();
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false, 'capell.roles.administrator' => $oldRole]);
    }
});

it('hands Recent changes and the chart their work-first sizes on the dashboard', function (): void {
    // The widget's own root element carries its grid span; tags inside the table have spans of their own.
    $rootTag = static fn (string $html): string => Str::before($html, '>');

    expect($rootTag(Livewire::test(DashboardRecentChangesTable::class)->html()))->toContain('--col-span-lg: 1 / -1;')
        ->and($rootTag(Livewire::test(DashboardRecentChangesTable::class, ['workFirstLayout' => true])->html()))->toContain('--col-span-lg: span 1 / span 1')
        ->and(Livewire::test(DashboardTrafficChart::class)->html())->not->toContain('max-height: 18rem')
        ->and(Livewire::test(DashboardTrafficChart::class, ['workFirstLayout' => true])->html())->toContain('max-height: 18rem');

    $workFirst = audienceLayoutRegions(DashboardAnalyticsAvailabilityEnum::Available);
    expect(audienceLayoutWidgetProperty($workFirst, DashboardRecentChangesTable::class, 'workFirstLayout'))->toBeTrue()
        ->and(audienceLayoutWidgetProperty($workFirst, DashboardTrafficChart::class, 'workFirstLayout'))->toBeTrue();
});

/**
 * The value the dashboard hands a widget for one property, found anywhere in its layout.
 *
 * @param  list<Component>  $components
 */
function audienceLayoutWidgetProperty(array $components, string $widget, string $property): mixed
{
    foreach ($components as $component) {
        if ($component instanceof LivewireComponent && $component->getComponent() === $widget) {
            return $component->getComponentProperties()[$property] ?? null;
        }

        if ($component instanceof LivewireComponent) {
            continue;
        }

        $found = audienceLayoutWidgetProperty(audienceLayoutChildren($component), $widget, $property);
        if ($found !== null) {
            return $found;
        }
    }

    return null;
}
