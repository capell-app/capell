<?php

declare(strict_types=1);

use Capell\Admin\Actions\AssignPermissionsToRole;
use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\GrantCapellDefaultRolePermissionsAction;
use Capell\Admin\Actions\SeedDefaultRolesAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardScheduledPublishingTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Admin\Tests\Fixtures\WorkFirstMetadataFixtureWidget;
use Capell\Core\Actions\FirstRun\RecordSitePublishedAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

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

    // An author writes pages but does not publish them: the editor role without Publish.
    $author = Role::findOrCreate('author', 'web');
    $author->syncPermissions(Role::findByName('editor', 'web')->permissions->reject(
        static fn ($permission): bool => $permission->name === CapellPermission::PublishPage->name(),
    ));
});

/**
 * The widgets ticked in the person's Edit dashboard form: what their dashboard is made of.
 *
 * @return list<string>
 */
function dashboardWidgetsShown(): array
{
    $data = Livewire::test(CapellDashboard::class)->mountAction('editWorkFirstLayout')->get('mountedActions.0.data');

    return array_values(array_merge(...array_map(
        static fn (string $group): array => $data['selected_' . $group] ?? [],
        ['work', 'content', 'performance', 'system', 'extensions'],
    )));
}

it('starts each role on the widgets fixed for it', function (string $role, array $shown, array $notShown): void {
    test()->actingAsRole($role);

    expect(dashboardWidgetsShown())->toEqualCanonicalizing($shown);
    foreach ($notShown as $class) {
        expect(dashboardWidgetsShown())->not->toContain($class);
    }
})->with([
    'author: own drafts and recent edits' => ['author', [PersonalDraftsWidget::class, DashboardRecentChangesTable::class], [DashboardScheduledPublishingTable::class, DashboardAlertsFilamentWidget::class]],
    'editor: adds scheduled pages' => ['editor', [PersonalDraftsWidget::class, DashboardScheduledPublishingTable::class, DashboardRecentChangesTable::class], [DashboardAlertsFilamentWidget::class]],
    'administrator: adds site health' => ['super_admin', [DashboardAlertsFilamentWidget::class, PersonalDraftsWidget::class, DashboardScheduledPublishingTable::class, DashboardRecentChangesTable::class], [DashboardTrafficChart::class]],
]);

it('shows the site health strip to an administrator and not to an editor', function (): void {
    $marker = trim(e(json_encode(['name' => resolve('livewire.factory')->resolveComponentName(DashboardAlertsFilamentWidget::class)], JSON_THROW_ON_ERROR)), '{}');

    test()->actingAsRole('editor');
    expect($this->get(CapellDashboard::getUrl())->assertOk()->getContent())->not->toContain($marker);

    test()->actingAsAdmin();
    expect($this->get(CapellDashboard::getUrl())->assertOk()->getContent())->toContain($marker);
});

it('leaves package widgets off until the person adds one, and keeps it for that person only', function (): void {
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);
    $other = test()->createUserWithRole('editor');
    test()->actingAsRole('editor');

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
    test()->actingAsRole('editor');

    Livewire::test(CapellDashboard::class)
        ->callAction('addDashboardWidget', data: ['widgets' => ['Not\\A\\Widget', PersonalDraftsWidget::class]]);

    expect(resolve(AdminWorkspacePreferenceStore::class)->dashboardLayout(test()->authenticatedUser()->refresh(), true))->toBeNull();
});

it('resets a changed dashboard to the role defaults', function (): void {
    CapellAdmin::registerDashboardFilamentWidget(WorkFirstMetadataFixtureWidget::class, DashboardEnum::Main);
    test()->actingAsRole('author');

    Livewire::test(CapellDashboard::class)->assertActionHidden('resetDashboard')
        ->callAction('addDashboardWidget', data: ['widgets' => [WorkFirstMetadataFixtureWidget::class]]);
    expect(dashboardWidgetsShown())->toContain(WorkFirstMetadataFixtureWidget::class);

    Livewire::test(CapellDashboard::class)->assertActionVisible('resetDashboard')->callAction('resetDashboard');

    expect(dashboardWidgetsShown())->toEqualCanonicalizing([PersonalDraftsWidget::class, DashboardRecentChangesTable::class])
        ->and(resolve(AdminWorkspacePreferenceStore::class)->dashboardLayout(test()->authenticatedUser()->refresh(), true))->toBeNull();
});
