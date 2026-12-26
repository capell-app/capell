<?php

declare(strict_types=1);

use Capell\Admin\Actions\Shield\LogRolePermissionChangesAction;
use Capell\Admin\Actions\Shield\ResetRoleToDefaultPermissionsAction;
use Capell\Admin\Actions\SyncAddedExtensionPermissionsAction;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Data\Shield\RolePermissionChangeSetData;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser as Person;
use Capell\Admin\Tests\Fixtures\Permissions\AuthorWritingPermissions;
use Capell\Admin\Tests\Fixtures\Permissions\DeclaredReportsPermissions;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\TableName;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/**
 * A site from before Capell noted what it gave: two sites, the default roles, and an extension whose rights no role
 * was given yet. Everything was made two years ago, and the log goes back to that day.
 */
beforeEach(function (): void {
    config(['auth.providers.users.model' => Person::class, 'filament-shield.panel_user.enabled' => true]);
    $this->sites = [Site::factory()->createOne(['name' => 'Alpha']), Site::factory()->createOne(['name' => 'Beta'])];
    SyncCapellPermissionsAction::run(PermissionSyncMode::Install);

    foreach (['vendor/author-writing' => AuthorWritingPermissions::class, 'vendor/declared-reports' => DeclaredReportsPermissions::class] as $name => $class) {
        $manifest = CapellManifestData::fromArray(capellManifestV3Array(name: $name, overrides: ['contributes' => [['type' => 'permission', 'class' => $class]]]));
        CapellCore::registerManifestPackage($manifest);
        CapellCore::forcePackageInstalled($manifest->name);
    }

    foreach (['fixture.write-articles', 'fixture.view-reports', 'fixture.publish-reports'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    DB::table(TableName::resolve('admin_permission_default_grants'))->delete();
    DB::table(TableName::resolve('admin_permission_default_role_grants'))->delete();
    Role::query()->update(['created_at' => now()->subYears(2)]);
    Permission::query()->update(['created_at' => now()->subYears(2)]);
    logStartsWith(id: 1, at: now()->subYears(2));
});

afterEach(function (): void {
    auth()->logout();
    rolesKeptPerSite(false);
});

dataset('role storage on upgrade', ['roles shared by every site' => false, 'roles per site' => true]);

function rolesKeptPerSite(bool $perSite, ?Site $site = null): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId($perSite ? $site?->getKey() : null);
    $registrar->forgetCachedPermissions();
}

function logStartsWith(int $id, mixed $at): void
{
    Activity::query()->delete();
    DB::table((new Activity)->getTable())->insert(['id' => $id, 'log_name' => 'default', 'description' => 'created', 'created_at' => $at, 'updated_at' => $at]);
}

/** What the Roles screen does when an owner ticks or unticks one permission and saves. */
function changeOnRolesScreen(string $roleName, string $permission, bool $holds): void
{
    $role = Role::findByName($roleName, 'web');
    $before = $role->permissions()->pluck('name')->all();
    // Whatever the role held that day, the log names this permission as the one that changed.
    $before = $holds ? array_diff($before, [$permission]) : [...array_diff($before, [$permission]), $permission];

    $after = $holds ? [...$before, $permission] : array_diff($before, [$permission]);
    $holds ? $role->givePermissionTo($permission) : $role->revokePermissionTo($permission);
    LogRolePermissionChangesAction::run($role, new RolePermissionChangeSetData(
        before: array_values($before),
        after: array_values($after),
        added: $holds ? [$permission] : [],
        removed: $holds ? [] : [$permission],
        unchanged: [],
    ));
}

function upgradeSite(): void
{
    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
}

function roleMay(string $role, string $permission): bool
{
    return Role::findByName($role, 'web')->hasPermissionTo($permission, 'web');
}

/** Somebody who has this role on Alpha and nothing on Beta. */
function personOnAlphaAs(string $role): Person
{
    $person = Person::query()->whereKey(test()->createUser()->getKey())->firstOrFail();
    GrantPanelAccessAction::run($person);
    DB::table('model_has_roles')->insert([
        'role_id' => Role::query()->where('name', $role)->whereNull('team_id')->firstOrFail()->getKey(),
        'model_type' => $person->getMorphClass(),
        'model_id' => $person->getKey(),
        'team_id' => $role === 'super_admin' ? null : test()->sites[0]->getKey(),
    ]);
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return Person::query()->whereKey($person->getKey())->firstOrFail();
}

it('leaves away what an owner took from a role, and gives the other roles theirs', function (string $role, string $permission, array $others, bool $perSite): void {
    changeOnRolesScreen($role, $permission, holds: false);

    foreach ($others as $other) {
        Role::findByName($other, 'web')->revokePermissionTo($permission);
    }

    upgradeSite();
    upgradeSite();

    rolesKeptPerSite($perSite);
    [$alpha, $beta] = $this->sites;
    $without = personOnAlphaAs($role);
    expect(roleMay($role, $permission))->toBeFalse()
        ->and($without->hasPermissionForSite($alpha, $permission))->toBeFalse()
        ->and($without->hasPermissionForSite($beta, $permission))->toBeFalse();

    foreach ($others as $other) {
        $with = personOnAlphaAs($other);
        expect($with->hasPermissionForSite($alpha, $permission))->toBeTrue($other)
            ->and($with->hasPermissionForSite($beta, $permission))->toBeFalse($other);
    }

    expect(roleMay('super_admin', $permission))->toBeTrue();
})->with([
    'an extension, Author' => ['author', 'fixture.write-articles', ['editor', 'administrator']],
    'an extension, Editor' => ['editor', 'fixture.write-articles', ['author', 'administrator']],
    'an extension, Administrator by name' => ['administrator', 'fixture.view-reports', ['editor']],
    'an extension, Administrator through Editor' => ['administrator', 'fixture.write-articles', ['author', 'editor']],
    'Capell, Editor' => ['editor', 'page.rollback', []],
    'Capell, Editor, page addresses' => ['editor', 'Update:PageUrl', []],
    'Capell, Administrator' => ['administrator', 'ManagePermissions:Site', []],
    'Capell, Administrator through Editor' => ['administrator', 'page.rollback', ['editor']],
])->with('role storage on upgrade');

it('opens the screen for the roles that hold the right', function (bool $taken): void {
    if ($taken) {
        changeOnRolesScreen('administrator', 'View:DashboardToolsPage', holds: false);
    } else {
        Role::findByName('administrator', 'web')->revokePermissionTo('View:DashboardToolsPage');
    }

    upgradeSite();

    foreach (['author' => false, 'editor' => false, 'administrator' => ! $taken, 'super_admin' => true] as $role => $opens) {
        $this->actingAs(personOnAlphaAs($role));
        $status = $this->get(PageEnum::DashboardTools->value::getUrl(['site' => $this->sites[0]->getKey()]))->baseResponse->getStatusCode();
        expect($status)->toBe($opens ? 200 : 403, $role);
    }
})->with(['taken away' => true, 'never given' => false]);

it('goes by the last change on the Roles screen', function (string $permission): void {
    changeOnRolesScreen('editor', $permission, holds: false);
    changeOnRolesScreen('editor', $permission, holds: true);
    // Lost without anybody deciding it, for example by restoring a table.
    Role::findByName('editor', 'web')->revokePermissionTo($permission);

    upgradeSite();

    expect(roleMay('editor', $permission))->toBeTrue();
})->with(['fixture.write-articles', 'page.rollback']);

it('gives a role nothing the site had already where the log no longer goes back that far', function (string $role, string $permission, bool $empty): void {
    Role::findByName($role, 'web')->revokePermissionTo($permission);
    $empty ? Activity::query()->delete() : logStartsWith(id: 5000, at: now()->subMonth());

    upgradeSite();
    expect(roleMay($role, $permission))->toBeFalse();
})->with([
    ['editor', 'fixture.write-articles'],
    ['administrator', 'fixture.view-reports'],
    ['editor', 'page.rollback'],
    ['administrator', 'page.rollback'],
])->with(['log cleared in part' => false, 'log cleared' => true]);

it('gives a right that is new to the site even where the log was cleared', function (string $permission): void {
    Role::findByName('editor', 'web')->revokePermissionTo($permission);
    Permission::findByName($permission, 'web')->forceFill(['created_at' => now()])->save();
    logStartsWith(id: 5000, at: now()->subMonth());

    upgradeSite();

    expect(roleMay('editor', $permission))->toBeTrue()
        ->and(roleMay('administrator', $permission))->toBeTrue();
})->with(['fixture.write-articles', 'page.rollback']);

it('gives a role its defaults where the log goes back to the first day', function (int $firstEntry): void {
    logStartsWith(id: $firstEntry, at: now()->subYears(2)->addMinutes(5));

    upgradeSite();

    expect(roleMay('editor', 'fixture.write-articles'))->toBeTrue()
        ->and(roleMay('author', 'fixture.write-articles'))->toBeTrue()
        ->and(roleMay('administrator', 'fixture.write-articles'))->toBeTrue();
})->with(['with its first entry' => 1, 'on a server that counts from another number' => 3]);

it('gives a default of Capell once, also when it was taken away in code', function (string $role, string $permission, bool $newInstall): void {
    $newInstall ? SyncCapellPermissionsAction::run(PermissionSyncMode::Install) : upgradeSite();
    expect(roleMay($role, $permission))->toBeTrue();
    Role::findByName($role, 'web')->revokePermissionTo($permission);

    upgradeSite();
    expect(roleMay($role, $permission))->toBeFalse();

    // The button on the role's page still sets it back.
    ResetRoleToDefaultPermissionsAction::run(Role::findByName($role, 'web'));
    upgradeSite();
    expect(roleMay($role, $permission))->toBeTrue();
})->with([['editor', 'page.rollback'], ['administrator', 'ManagePermissions:Site']])->with(['since an upgrade' => false, 'since the install' => true]);

it('leaves away what an owner took when the extension is added again', function (): void {
    changeOnRolesScreen('editor', 'fixture.write-articles', holds: false);
    // Removed together with its data, so its permission is made anew.
    Permission::query()->where('name', 'like', 'fixture.%')->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    SyncAddedExtensionPermissionsAction::run(new AddedExtensionsData(['vendor/author-writing' => now()->subMinute()->getTimestamp()]));

    expect(roleMay('editor', 'fixture.write-articles'))->toBeFalse()
        ->and(roleMay('author', 'fixture.write-articles'))->toBeTrue();
});
