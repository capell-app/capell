<?php

declare(strict_types=1);

use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Core\Models\Site;
use Capell\Core\Support\TableName;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

const WRITES_PAGES = ['ViewAny:Page', 'View:Page', 'Create:Page', 'EditContent:Page', 'EditLayout:Page', 'Update:Page'];
const WRITES_MEDIA = ['ViewAny:Media', 'View:Media', 'Create:Media', 'Update:Media'];
const PAGE_ADDRESSES = ['ViewAny:PageUrl', 'View:PageUrl', 'Create:PageUrl', 'Update:PageUrl'];
const SEES_MENUS = ['ViewAny:Navigation', 'View:Navigation'];
const REDIRECTS = ['ViewAny:Redirect', 'View:Redirect', 'Create:Redirect', 'Update:Redirect', 'Delete:Redirect'];

/** What `admin` was given up to 1.0.91, less the resources every site shares, which no Author or Editor held. */
const ADMIN_TO_1_0_91 = [
    ...WRITES_PAGES, ...WRITES_MEDIA, ...SEES_MENUS, ...REDIRECTS,
    'Delete:Page', 'Restore:Page', 'ManageRestrictions:Page', 'page.rollback', 'impersonate_users', 'Create:Navigation', 'Update:Navigation',
    'Delete:Navigation', 'ViewAny:Site', 'View:Site', 'Update:Site', 'UpdateOwn:Site', 'ManagePermissions:Site', 'Delete:Media',
];
const AUTHOR_FROM_1_0_92 = [...WRITES_PAGES, ...PAGE_ADDRESSES, ...WRITES_MEDIA];
const EDITOR_FROM_1_0_92 = [...AUTHOR_FROM_1_0_92, 'Publish:Page', 'page.rollback', 'Restore:Page', 'View:RecentlyDeletedPage'];
const ADMINISTRATOR_1_0_92 = [
    ...EDITOR_FROM_1_0_92, ...SEES_MENUS, ...REDIRECTS, 'Delete:Page', 'Delete:Media', 'Create:Navigation', 'Update:Navigation', 'Delete:Navigation',
    'Reorder:Navigation', 'ViewAny:Site', 'View:Site', 'Update:Site', 'ViewAny:User', 'View:User', 'Create:User', 'Update:User', 'UpdateOwn:Site',
    'ManagePermissions:Site', 'ManageRestrictions:Page', 'View:SitemapPage', 'View:SiteAdminMetricsPage', 'View:DashboardToolsPage',
];

/** The default lists as each release shipped them, copied from its tag; releases between two of these share the earlier list. */
dataset('older default lists', [
    '1.0.12' => [['admin' => ADMIN_TO_1_0_91, 'editor' => [...WRITES_PAGES, ...SEES_MENUS, ...WRITES_MEDIA]]],
    '1.0.81 to 1.0.91' => [['admin' => ADMIN_TO_1_0_91, 'editor' => [...WRITES_PAGES, ...PAGE_ADDRESSES, 'page.rollback', ...SEES_MENUS, ...WRITES_MEDIA]]],
    '1.0.92' => [['administrator' => ADMINISTRATOR_1_0_92, 'editor' => EDITOR_FROM_1_0_92, 'author' => AUTHOR_FROM_1_0_92]],
    '1.0.93 to 1.0.97' => [[
        'administrator' => [...array_diff(ADMINISTRATOR_1_0_92, REDIRECTS), 'Delete:PageUrl'],
        'editor' => EDITOR_FROM_1_0_92,
        'author' => AUTHOR_FROM_1_0_92,
    ]],
]);

beforeEach(function (): void {
    config(['auth.providers.users.model' => Person::class]);
    $this->site = Site::factory()->createOne();
});

afterEach(function (): void {
    auth()->logout();
    useRolesPerSite(false);
    config(['capell.install.mode' => 'standalone']);
});

function useRolesPerSite(bool $perSite, ?Site $site = null): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId($perSite ? $site?->getKey() : null);
    $registrar->forgetCachedPermissions();
}

/** @param array<string, list<string>> $rolePermissions */
function installedWith(array $rolePermissions): void
{
    foreach ($rolePermissions as $name => $permissions) {
        $role = Role::findOrCreate($name, 'web');

        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    }
}

/**
 * The role migrations an install from before 1.0.92 runs, then the permission step of the upgrade.
 *
 * @param  array<string, list<string>>  $rolePermissions
 */
function upgradeFrom(array $rolePermissions): void
{
    if (array_key_exists('admin', $rolePermissions)) {
        foreach (['2026_11_14_000001_grant_publish_page_where_update_page_is_granted', '2026_12_10_000001_grant_recently_deleted_where_restore_page_is_granted', '2026_12_10_000030_move_standalone_roles_to_the_three_default_roles'] as $migration) {
            (require dirname(__DIR__, 3) . '/database/migrations/' . $migration . '.php')->up();
        }
    }

    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);
}

/** @return list<string> */
function roleHolds(string $role): array
{
    return array_values(Role::findByName($role, 'web')->permissions()->pluck('name')->sort()->values()->all());
}

function personOnSiteWith(string $role): Person
{
    $person = Person::query()->whereKey(test()->createUser()->getKey())->firstOrFail();
    DB::table('model_has_roles')->insert([
        'role_id' => Role::query()->where('name', $role)->where('guard_name', 'web')->firstOrFail()->getKey(),
        'model_type' => $person->getMorphClass(),
        'model_id' => $person->getKey(),
        'team_id' => test()->site->getKey(),
    ]);

    return $person;
}

/** @return array{list<array<string, mixed>>, list<array<string, mixed>>, int} */
function storedRolePermissions(): array
{
    $rows = static fn (string $table, string ...$order): array => array_values(DB::table($table)->orderBy($order[0])->orderBy($order[1] ?? $order[0])->get()->map(static fn (object $row): array => (array) $row)->all());

    return [$rows('role_has_permissions', 'role_id', 'permission_id'), $rows(TableName::resolve('admin_permission_default_role_grants'), 'id'), Role::query()->count()];
}

it('leaves Administrator holding all that Author and Editor hold after one upgrade, and a second changes nothing', function (array $rolePermissions, bool $perSite): void {
    useRolesPerSite($perSite);
    installedWith($rolePermissions);

    upgradeFrom($rolePermissions);

    expect(array_values(array_diff([...roleHolds('editor'), ...roleHolds('author')], roleHolds('administrator'))))->toBe([])
        ->and(roleHolds('editor'))->toContain('Update:PageUrl')
        ->and(roleHolds('administrator'))->not->toContain('Delete:Site');

    $before = storedRolePermissions();
    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);
    expect(storedRolePermissions())->toEqual($before);

    // Up to 1.0.91 the default role did not manage people, and the upgrade does not decide that for the owner.
    Role::findByName('administrator', 'web')->givePermissionTo(Permission::findOrCreate('Update:User', 'web'));
    $administrator = personOnSiteWith('administrator');
    $people = ['editor' => personOnSiteWith('editor'), 'author' => personOnSiteWith('author')];
    useRolesPerSite($perSite, test()->site);

    foreach ($people as $role => $person) {
        expect(Gate::forUser($administrator)->allows('update', $person))->toBeTrue($role);
    }
})->with('older default lists')->with(['roles shared by every site' => false, 'roles per site' => true]);

it('does not hand back a default taken from Administrator after an upgrade gave it', function (string $permission): void {
    installedWith(['admin' => ADMIN_TO_1_0_91, 'editor' => [...WRITES_PAGES, ...PAGE_ADDRESSES, 'page.rollback']]);
    upgradeFrom(['admin' => ADMIN_TO_1_0_91]);
    expect(roleHolds('administrator'))->toContain($permission);

    Role::findByName('administrator', 'web')->revokePermissionTo($permission);
    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);

    expect(roleHolds('administrator'))->not->toContain($permission)
        ->and(roleHolds('editor'))->toContain($permission);
})->with(['Update:PageUrl', 'page.rollback']);

it('does not hand back a default taken from Administrator since a new install', function (): void {
    SyncCapellPermissionsAction::run(PermissionSyncMode::Install);
    Role::findByName('administrator', 'web')->revokePermissionTo('Update:PageUrl');

    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);

    expect(roleHolds('administrator'))->not->toContain('Update:PageUrl');
});

it('leaves the roles of an embedded host alone', function (): void {
    installedWith(['administrator' => ['View:Page'], 'editor' => [...WRITES_PAGES, ...PAGE_ADDRESSES]]);
    config(['capell.install.mode' => 'embedded']);
    $before = storedRolePermissions();

    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);

    expect(storedRolePermissions())->toEqual($before);
});
