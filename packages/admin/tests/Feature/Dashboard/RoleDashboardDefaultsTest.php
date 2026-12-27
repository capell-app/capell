<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\GrantCapellDefaultRolePermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\DashboardRegionEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardApprovalsTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardKpisFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardScheduledPublishingTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\ContentStatusWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\GettingStartedDashboardWidget;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\PageDefaultsDashboard;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\SwitchableDashboardWidget;
use Capell\Admin\Tests\Fixtures\WorkFirstMetadataFixtureWidget;
use Capell\Core\Actions\FirstRun\RecordSitePublishedAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    // A fresh install's permissions and default roles, and one live site, so the dashboard is past first run.
    EnsureCapellPermissionsAction::run();
    AssignPermissionsToRole::run(resources: ResourceEnum::cases(), pages: PageEnum::cases());
    GrantCapellDefaultRolePermissionsAction::run(PermissionSyncMode::Install);
    SeedDefaultRolesAction::run();

    $site = Site::factory()->createOne();
    Page::factory()->home()->site($site)->createOne(['visible_from' => now()->subMonth()]);
    RecordSitePublishedAction::run($site->id);
});

/** Signs in someone who holds the role on the site, as an invited editor or author does. */
function actingAsDashboardRole(string $role): User
{
    $user = test()->createUserWithRole($role);
    $user->assignedSiteIds = collect([(int) Site::query()->value('id')]);

    test()->actingAs($user);

    return $user;
}

/**
 * The widgets ticked in the person's Edit dashboard form: what their dashboard is made of.
 *
 * @return list<string>
 */
function dashboardWidgetsShown(string $page = CapellDashboard::class): array
{
    $data = Livewire::test($page)->mountAction('editWorkFirstLayout')->get('mountedActions.0.data');

    return array_values(array_merge(...array_map(
        static fn (string $group): array => $data['selected_' . $group] ?? [],
        ['work', 'content', 'performance', 'system', 'extensions'],
    )));
}

it('starts each role on the widgets fixed for it', function (string $role, array $shown, array $notShown): void {
    actingAsDashboardRole($role);

    expect(dashboardWidgetsShown())->toEqualCanonicalizing($shown);
    foreach ($notShown as $class) {
        expect(dashboardWidgetsShown())->not->toContain($class);
    }
})->with([
    'author (may not publish): own drafts and recent edits' => ['author', [ContentStatusWidget::class, PersonalDraftsWidget::class, DashboardRecentChangesTable::class], [DashboardApprovalsTable::class, DashboardScheduledPublishingTable::class, DashboardAlertsFilamentWidget::class]],
    'editor (may publish): adds pages to review and scheduled pages' => ['editor', [ContentStatusWidget::class, PersonalDraftsWidget::class, DashboardApprovalsTable::class, DashboardScheduledPublishingTable::class, DashboardRecentChangesTable::class], [DashboardAlertsFilamentWidget::class]],
    'administrator: adds site health' => ['super_admin', [DashboardAlertsFilamentWidget::class, ContentStatusWidget::class, PersonalDraftsWidget::class, DashboardApprovalsTable::class, DashboardScheduledPublishingTable::class, DashboardRecentChangesTable::class], [DashboardTrafficChart::class]],
]);

it('shows the site health strip to an administrator and not to someone who only publishes', function (): void {
    actingAsDashboardRole('editor');
    Livewire::test(CapellDashboard::class)->assertOk()->assertDontSeeLivewire(DashboardAlertsFilamentWidget::class);

    actingAsDashboardRole('super_admin');
    Livewire::test(CapellDashboard::class)->assertOk()->assertSeeLivewire(DashboardAlertsFilamentWidget::class);
});

it('leaves package widgets off until the person adds one, and keeps it for that person only', function (): void {
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);
    $other = actingAsDashboardRole('editor');
    actingAsDashboardRole('editor');

    expect(dashboardWidgetsShown())->not->toContain(WorkFirstMetadataFixtureWidget::class);

    Livewire::test(CapellDashboard::class)
        ->callAction('addDashboardWidget', data: ['widgets' => [WorkFirstMetadataFixtureWidget::class]])
        ->assertHasNoActionErrors();

    expect(dashboardWidgetsShown())->toContain(WorkFirstMetadataFixtureWidget::class)
        ->toContain(PersonalDraftsWidget::class, DashboardScheduledPublishingTable::class, DashboardRecentChangesTable::class)
        ->and(resolve(AdminWorkspacePreferenceStore::class)->dashboardLayout($other->refresh(), true))->toBeNull();

    test()->actingAs($other);
    expect(dashboardWidgetsShown())->not->toContain(WorkFirstMetadataFixtureWidget::class);
});

it('offers only widgets the person does not have yet and ignores a key it did not offer', function (): void {
    actingAsDashboardRole('editor');

    Livewire::test(CapellDashboard::class)
        ->callAction('addDashboardWidget', data: ['widgets' => ['Not\\A\\Widget', PersonalDraftsWidget::class]]);

    expect(resolve(AdminWorkspacePreferenceStore::class)->dashboardLayout(test()->authenticatedUser()->refresh(), true))->toBeNull();
});

it('resets a changed dashboard to the role defaults', function (): void {
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);
    actingAsDashboardRole('author');

    expect(Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')->getMountedActionModalHtml())->not->toContain(__('capell-admin::dashboard.reset_to_default'));
    Livewire::test(CapellDashboard::class)
        ->callAction('addDashboardWidget', data: ['widgets' => [WorkFirstMetadataFixtureWidget::class]]);
    expect(dashboardWidgetsShown())->toContain(WorkFirstMetadataFixtureWidget::class);

    Livewire::test(CapellDashboard::class)->callAction([TestAction::make('editWorkFirstLayout'), TestAction::make('resetDashboard')]);

    expect(dashboardWidgetsShown())->toEqualCanonicalizing([ContentStatusWidget::class, PersonalDraftsWidget::class, DashboardRecentChangesTable::class])
        ->and(resolve(AdminWorkspacePreferenceStore::class)->dashboardLayout(test()->authenticatedUser()->refresh(), true))->toBeNull();
});

it('keeps the status strip and headline figures on a layout saved before Edit dashboard offered them, until the person hides them', function (): void {
    $admin = actingAsDashboardRole('super_admin');
    $store = resolve(AdminWorkspacePreferenceStore::class);
    // The earlier Edit dashboard saved only the widgets it listed, which never included the strip or the figures.
    $store->saveDashboardPreferences($admin, true, [PersonalDraftsWidget::class, DashboardRecentChangesTable::class], [], []);

    Livewire::test(CapellDashboard::class)->assertOk()
        ->assertSeeLivewire(DashboardAlertsFilamentWidget::class)
        ->assertSeeLivewire(DashboardKpisFilamentWidget::class);

    $store->saveDashboardPreferences($admin, true, [PersonalDraftsWidget::class, DashboardRecentChangesTable::class], [DashboardKpisFilamentWidget::class], []);

    Livewire::test(CapellDashboard::class)->assertOk()
        ->assertSeeLivewire(DashboardAlertsFilamentWidget::class)
        ->assertDontSeeLivewire(DashboardKpisFilamentWidget::class);
});

it('does not bring the headline figures back when someone on the role defaults adds a widget', function (): void {
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);
    actingAsDashboardRole('super_admin');

    Livewire::test(CapellDashboard::class)->callAction('addDashboardWidget', data: ['widgets' => [WorkFirstMetadataFixtureWidget::class]]);

    expect(dashboardWidgetsShown())->toContain(WorkFirstMetadataFixtureWidget::class, DashboardAlertsFilamentWidget::class)
        ->not->toContain(DashboardKpisFilamentWidget::class);
    Livewire::test(CapellDashboard::class)->assertDontSeeLivewire(DashboardKpisFilamentWidget::class);
});

it('stops showing a saved widget once the person may no longer see it', function (): void {
    CapellAdmin::registerDashboardFilamentWidget(SwitchableDashboardWidget::class, DashboardEnum::Main);
    actingAsDashboardRole('editor');
    SwitchableDashboardWidget::$visible = true;

    try {
        Livewire::test(CapellDashboard::class)->callAction('addDashboardWidget', data: ['widgets' => [SwitchableDashboardWidget::class]]);
        Livewire::test(CapellDashboard::class)->assertSeeLivewire(SwitchableDashboardWidget::class);

        SwitchableDashboardWidget::$visible = false;

        Livewire::test(CapellDashboard::class)->assertOk()->assertDontSeeLivewire(SwitchableDashboardWidget::class);
        expect(dashboardWidgetsShown())->not->toContain(SwitchableDashboardWidget::class)
            ->and(resolve(AdminWorkspacePreferenceStore::class)->dashboardLayout(test()->authenticatedUser()->refresh(), true))->toContain(SwitchableDashboardWidget::class);
    } finally {
        SwitchableDashboardWidget::$visible = true;
    }
});

it('starts a dashboard page built on the home dashboard with its own widget, which the home dashboard leaves out', function (): void {
    CapellAdmin::registerDashboardFilamentWidget(SwitchableDashboardWidget::class, DashboardEnum::Main);
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);
    actingAsDashboardRole('author');

    expect(dashboardWidgetsShown(PageDefaultsDashboard::class))->toEqualCanonicalizing([SwitchableDashboardWidget::class, ContentStatusWidget::class, PersonalDraftsWidget::class, DashboardRecentChangesTable::class])
        ->and(dashboardWidgetsShown())->not->toContain(SwitchableDashboardWidget::class);

    // A layout saved on the home dashboard still leaves the page's own widget on that page.
    Livewire::test(CapellDashboard::class)->callAction('addDashboardWidget', data: ['widgets' => [WorkFirstMetadataFixtureWidget::class]]);

    expect(dashboardWidgetsShown(PageDefaultsDashboard::class))->toContain(SwitchableDashboardWidget::class, WorkFirstMetadataFixtureWidget::class)
        ->and(dashboardWidgetsShown())->not->toContain(SwitchableDashboardWidget::class);
});

it("leads an author's dashboard on a live site with a pinned setup list until its steps are done", function (): void {
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Setup, GettingStartedDashboardWidget::class, DashboardEnum::Main);
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Setup, SwitchableDashboardWidget::class, DashboardEnum::Main);
    actingAsDashboardRole('author');

    try {
        $dashboard = Livewire::test(CapellDashboard::class)->assertOk()
            ->assertSeeLivewire(GettingStartedDashboardWidget::class)
            // Only a pinned list leads; anything else in the region is still for people to add.
            ->assertDontSeeLivewire(SwitchableDashboardWidget::class);

        expect(dashboardWidgetsShown())->toContain(GettingStartedDashboardWidget::class)
            ->and($dashboard->html())->toMatch('/getting-started-dashboard-widget.*(dashboard-recent-changes-table|content-status-widget)/s')
            ->not->toMatch('/(dashboard-recent-changes-table|content-status-widget).*getting-started-dashboard-widget/s');

        GettingStartedDashboardWidget::$stepsLeft = false;

        Livewire::test(CapellDashboard::class)->assertOk()->assertDontSeeLivewire(GettingStartedDashboardWidget::class);
        expect(dashboardWidgetsShown())->toEqualCanonicalizing([ContentStatusWidget::class, PersonalDraftsWidget::class, DashboardRecentChangesTable::class]);
    } finally {
        GettingStartedDashboardWidget::$stepsLeft = true;
    }
});

it('shows a pinned setup list once on a page that also names it, and not to someone who hid it', function (): void {
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Setup, GettingStartedDashboardWidget::class, DashboardEnum::Main);
    $author = actingAsDashboardRole('author');

    expect(substr_count(Livewire::test(PageDefaultsDashboard::class)->html(), 'getting-started-dashboard-widget'))
        ->toBe(substr_count(Livewire::test(CapellDashboard::class)->html(), 'getting-started-dashboard-widget'));

    resolve(AdminWorkspacePreferenceStore::class)->saveDashboardPreferences($author, true, [PersonalDraftsWidget::class], [GettingStartedDashboardWidget::class], []);

    Livewire::test(CapellDashboard::class)->assertOk()->assertDontSeeLivewire(GettingStartedDashboardWidget::class);
});

it('leads with a pinned setup list for someone who arranged their dashboard before it was there', function (): void {
    $author = actingAsDashboardRole('author');
    resolve(AdminWorkspacePreferenceStore::class)->saveDashboardPreferences($author, true, [PersonalDraftsWidget::class], [], []);
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Setup, GettingStartedDashboardWidget::class, DashboardEnum::Main);

    Livewire::test(CapellDashboard::class)->assertOk()->assertSeeLivewire(GettingStartedDashboardWidget::class);
    expect(dashboardWidgetsShown())->toContain(GettingStartedDashboardWidget::class, PersonalDraftsWidget::class);
});

it("leaves a pinned setup list out while Capell's own list leads a site that is still being set up", function (): void {
    CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Setup, GettingStartedDashboardWidget::class, DashboardEnum::Main);
    actingAsDashboardRole('super_admin');
    Page::query()->update(['visible_from' => PublishSentinel::draftValue()]);
    Site::query()->update(['meta' => null]);

    Livewire::test(CapellDashboard::class)->assertOk()
        ->assertSeeLivewire(FirstRunChecklistFilamentWidget::class)
        ->assertDontSeeLivewire(GettingStartedDashboardWidget::class);
});
