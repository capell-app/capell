<?php

declare(strict_types=1);

use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Data\Users\UserInvitationData;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRoleRestriction;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

const ROLE_MIGRATIONS = [
    '2026_11_13_000002_clear_unused_default_roles',
    '2026_11_14_000001_grant_publish_page_where_update_page_is_granted',
    '2026_11_14_000002_keep_a_new_author_role_without_publish',
    '2026_12_10_000001_grant_recently_deleted_where_restore_page_is_granted',
    '2026_12_10_000030_move_standalone_roles_to_the_three_default_roles',
];
const OLD_EDITOR = [
    'ViewAny:Page', 'View:Page', 'Create:Page', 'EditContent:Page', 'EditLayout:Page', 'Update:Page',
    'ViewAny:Media', 'View:Media', 'Create:Media', 'Update:Media', 'ViewAny:Navigation', 'View:Navigation',
];
/** An `admin` role whose owner took away `Delete:Page` and `Delete:Navigation`. */
const TAILORED_ADMIN = [
    ...OLD_EDITOR, 'Restore:Page', 'ManageRestrictions:Page', 'page.rollback', 'Delete:Media', 'Create:Navigation', 'Update:Navigation',
    'ViewAny:Site', 'View:Site', 'Update:Site', 'UpdateOwn:Site', 'ManagePermissions:Site',
];

/**
 * A site from before the three default roles, with the code already updated and the migrations still to run.
 * Its permission rows are the ones that release had, so a default role made now holds only those.
 */
function siteBeforeDefaultRoles(): void
{
    Date::setTestNow(CarbonImmutable::parse('2026-10-26 09:00:00'));
    DB::table('migrations')->whereIn('migration', ROLE_MIGRATIONS)->delete();
    Role::query()->whereIn('name', ['admin', 'author', 'editor', 'administrator'])->delete();

    foreach ([...TAILORED_ADMIN, 'Delete:Page', 'Delete:Navigation', 'ViewAny:User', 'View:User', 'Create:User', 'Update:User'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    Role::findOrCreate('admin', 'web')->syncPermissions(TAILORED_ADMIN);
    Role::findOrCreate('editor', 'web')->syncPermissions(OLD_EDITOR);
    Role::findOrCreate('newsletter', 'web')->syncPermissions(['View:Page', 'Update:Page']);
    Date::setTestNow(CarbonImmutable::parse('2026-12-24 09:21:09'));
}

/** What releases before this one did while the Users list was drawn: create each default role that was missing. */
function drawUsersListOnEarlierRelease(): void
{
    SeedRolePresetRolesAction::run(syncExisting: false);
}

function runRoleMigrations(string ...$migrations): void
{
    Date::setTestNow(now()->addMinute());
    Artisan::call('migrate', ['--force' => true, '--realpath' => true, '--path' => array_map(
        static fn (string $migration): string => dirname(__DIR__, 3) . '/database/migrations/' . $migration . '.php',
        $migrations === [] ? ROLE_MIGRATIONS : array_values($migrations),
    )]);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
}

function upgradeRoles(): void
{
    runRoleMigrations();
    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);
}

/** @return array<string, list<string>> */
function permissionsByRole(): array
{
    return Role::query()->whereNot('name', 'super_admin')->orderBy('name')->get()
        ->mapWithKeys(static fn (Role $role): array => [$role->name => array_values($role->permissions()->pluck('name')->sort()->values()->all())])
        ->all();
}

/** @return array<string, list<array<string, mixed>>> */
function storedAccess(): array
{
    $stored = [];

    foreach (['roles', 'permissions', 'role_has_permissions', 'model_has_roles', 'model_has_permissions', 'settings'] as $table) {
        $stored[$table] = array_values(DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->sort()->all());
    }

    return $stored;
}

it('draws the dashboard, every list and every page without writing roles, permissions or settings', function (): void {
    test()->actingAsAdmin();
    Page::factory()->withTranslations()->createOne();
    Role::query()->whereIn('name', ['author', 'editor', 'administrator'])->delete();
    $writes = [];
    $before = storedAccess();
    DB::listen(static function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b.*?["`](roles|permissions|role_has_permissions|model_has_roles|model_has_permissions|settings)["`]/is', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    $panel = Filament::getDefaultPanel();
    $drawn = 0;

    test()->get($panel->getUrl() ?? '')->assertOk();

    foreach ($panel->getResources() as $resource) {
        $list = $resource::getPages()['index']->getPage();
        Livewire::test($list)->assertOk();
        expect($writes)->toBe([], $list);
        $drawn++;
    }

    foreach ($panel->getPages() as $page) {
        // A page about one record, such as one extension, has no address of its own.
        if (str_contains($page::getSlug($panel), '{')) {
            continue;
        }

        expect(test()->get($page::getUrl())->status())->toBeLessThan(500, $page);
        expect($writes)->toBe([], $page);
        $drawn++;
    }

    expect($drawn)->toBeGreaterThan(20)
        ->and(storedAccess())->toEqual($before);
});

it('offers only the default roles the site has, and creates one when it is given to somebody', function (): void {
    Notification::fake();
    $owner = test()->createUserWithRole('super_admin');
    test()->actingAs($owner);
    siteBeforeDefaultRoles();
    Site::factory()->createOne();

    Livewire::test(ListUsers::class)->assertOk()->assertActionVisible('inviteUser');

    expect(InviteUserAction::grantablePresets($owner))->toBe([RolePreset::Editor])
        ->and(Role::query()->whereIn('name', ['author', 'administrator'])->exists())->toBeFalse();

    Role::query()->where('name', 'editor')->delete();
    Livewire::test(ListUsers::class)->assertOk()->assertActionHidden('inviteUser');
    expect(InviteUserAction::hasGrantablePreset($owner))->toBeFalse();

    expect(static fn (): mixed => InviteUserAction::run(new UserInvitationData('Same Person', $owner->email, RolePreset::Author), $owner))
        ->toThrow(ValidationException::class)
        ->and(Role::query()->where('name', 'author')->exists())->toBeFalse();

    $author = InviteUserAction::run(new UserInvitationData('New Author', 'author@example.test', RolePreset::Author), $owner);

    expect($author->exists)->toBeTrue()
        ->and(Role::query()->where('name', 'author')->exists())->toBeTrue()
        ->and(Role::query()->whereIn('name', ['administrator', 'editor'])->exists())->toBeFalse();
});

it('creates a default role for every site, whichever site is selected', function (): void {
    $site = Site::factory()->createOne();
    $registrar = resolve(PermissionRegistrar::class);
    config(['permission.teams' => true]);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId($site->getKey());

    try {
        $role = InviteUserAction::roleFor(RolePreset::Author);
    } finally {
        config(['permission.teams' => false]);
        $registrar->teams = false;
        $registrar->setPermissionsTeamId(null);
    }

    expect($role->getAttributes()['team_id'])->toBeNull();
});

it('ends with the same roles whether or not the Users list was opened before the upgrade', function (Closure $visit): void {
    test()->actingAsAdmin();
    siteBeforeDefaultRoles();
    DB::beginTransaction();
    upgradeRoles();
    $undisturbed = permissionsByRole();
    DB::rollBack();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    Date::setTestNow(CarbonImmutable::parse('2026-12-24 09:21:09'));

    $visit();
    upgradeRoles();

    expect(permissionsByRole())->toEqual($undisturbed)
        ->and($undisturbed)->not->toHaveKey('admin')
        ->and($undisturbed['administrator'])->toContain(...TAILORED_ADMIN)
        ->not->toContain('Delete:Page')->not->toContain('Delete:Navigation')->not->toContain('Create:User')
        ->and($undisturbed['author'])->toContain('Update:Page')->not->toContain('Publish:Page')
        ->and($undisturbed['editor'])->toContain('Publish:Page')
        ->and($undisturbed['newsletter'])->toContain('Publish:Page');
})->with([
    'on this release' => [static fn (): mixed => Livewire::test(ListUsers::class)->assertOk()],
    'on an earlier release' => [drawUsersListOnEarlierRelease(...)],
    'on an earlier release, while its upgrade had stopped half way' => [static function (): void {
        runRoleMigrations('2026_11_14_000001_grant_publish_page_where_update_page_is_granted');
        drawUsersListOnEarlierRelease();
    }],
    'on an earlier release, before its upgrade stopped at the last step' => [static function (): void {
        runRoleMigrations('2026_11_14_000001_grant_publish_page_where_update_page_is_granted', '2026_12_10_000001_grant_recently_deleted_where_restore_page_is_granted');
        drawUsersListOnEarlierRelease();
    }],
]);

it('leaves a new Author role that people hold without publish, and with its holders', function (): void {
    siteBeforeDefaultRoles();
    drawUsersListOnEarlierRelease();
    $holder = test()->createUser();
    $holder->assignRole('author');

    $before = Role::findByName('author', 'web');

    upgradeRoles();

    $after = Role::findByName('author', 'web');
    expect($after->getKey())->toBe($before->getKey())
        ->and($after->permissions()->pluck('name')->all())->toContain('Update:Page')->not->toContain('Publish:Page')
        ->and($after->updated_at?->toDateTimeString())->toBe('2026-12-24 09:21:09')
        ->and($holder->fresh()?->hasRole('author'))->toBeTrue();
});

it('lets an author role the site made itself publish as before', function (): void {
    siteBeforeDefaultRoles();
    Date::setTestNow(CarbonImmutable::parse('2026-10-27 09:00:00'));
    Role::findOrCreate('author', 'web')->syncPermissions(['View:Page', 'Update:Page', 'Delete:Page']);

    upgradeRoles();

    expect(Role::findByName('author', 'web')->permissions()->pluck('name')->all())->toContain('Publish:Page', 'Delete:Page');
});

it('keeps an author role the site made itself, with publish, when it holds exactly the default list', function (bool $held): void {
    siteBeforeDefaultRoles();
    Date::setTestNow(CarbonImmutable::parse('2026-10-25 09:00:00'));
    $defaults = [
        'ViewAny:Page', 'View:Page', 'Create:Page', 'Update:Page', 'EditContent:Page', 'EditLayout:Page',
        'ViewAny:PageUrl', 'View:PageUrl', 'Create:PageUrl', 'Update:PageUrl',
        'ViewAny:Media', 'View:Media', 'Create:Media', 'Update:Media',
    ];

    foreach ($defaults as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    Date::setTestNow(CarbonImmutable::parse('2026-10-27 09:00:00'));
    $author = Role::findOrCreate('author', 'web');
    $author->syncPermissions($defaults);

    $holder = test()->createUser();

    if ($held) {
        $holder->assignRole($author);
    }

    Date::setTestNow(CarbonImmutable::parse('2026-12-24 09:21:09'));
    upgradeRoles();

    $after = Role::findByName('author', 'web');
    expect($after->getKey())->toBe($author->getKey())
        ->and($after->created_at?->toDateTimeString())->toBe('2026-10-27 09:00:00')
        ->and($after->permissions()->pluck('name')->all())->toContain('Update:Page', 'Publish:Page')
        ->and($holder->fresh()?->hasRole('author'))->toBe($held);
})->with([
    'held by people, who could publish before' => [true],
    'held by nobody' => [false],
]);

it('takes nothing from an Administrator role that was edited or is in use', function (Closure $use, string $kept): void {
    siteBeforeDefaultRoles();
    drawUsersListOnEarlierRelease();
    $administrator = Role::findByName('administrator', 'web');
    $use($administrator);

    upgradeRoles();

    expect(Role::findByName('administrator', 'web')->getKey())->toBe($administrator->getKey())
        ->and(Role::findByName('administrator', 'web')->permissions()->pluck('name')->all())->toContain($kept)
        ->and(Role::query()->where('name', 'admin')->exists())->toBeFalse();
})->with([
    'given another permission' => [static fn (Role $role): mixed => $role->givePermissionTo(Permission::findOrCreate('Export:Order', 'web')), 'Export:Order'],
    'one permission taken away' => [static fn (Role $role): mixed => $role->revokePermissionTo('Create:User'), 'Update:User'],
    'held by somebody' => [static fn (Role $role): mixed => test()->createUser()->assignRole($role), 'Create:User'],
    'a page is restricted to it' => [static function (Role $role): void {
        $page = Page::factory()->createOne();
        PageRoleRestriction::query()->create(['restrictable_type' => $page->getMorphClass(), 'restrictable_id' => $page->getKey(), 'role_id' => $role->getKey()]);
    }, 'Create:User'],
]);

it('changes no role on a site whose roles were moved already, or in an embedded install', function (bool $moved): void {
    siteBeforeDefaultRoles();
    drawUsersListOnEarlierRelease();
    config(['capell.install.mode' => $moved ? 'standalone' : 'embedded']);

    if ($moved) {
        DB::table('migrations')->insert(array_map(static fn (string $migration): array => ['migration' => $migration, 'batch' => 1], [ROLE_MIGRATIONS[1], ROLE_MIGRATIONS[3], ROLE_MIGRATIONS[4]]));
    }

    $before = storedAccess();

    try {
        runRoleMigrations(ROLE_MIGRATIONS[0], ROLE_MIGRATIONS[2]);
    } finally {
        config(['capell.install.mode' => 'standalone']);
    }

    expect(storedAccess())->toEqual($before)
        ->and(DB::table('migrations')->whereIn('migration', [ROLE_MIGRATIONS[0], ROLE_MIGRATIONS[2]])->count())->toBe(2);
})->with(['roles moved already' => true, 'embedded' => false]);
