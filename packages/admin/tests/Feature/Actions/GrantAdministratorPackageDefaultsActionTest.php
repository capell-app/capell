<?php

declare(strict_types=1);

use Capell\Admin\Actions\SyncAddedExtensionPermissionsAction;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Support\Upgrade\RefreshAdminPanelUpgradeTask;
use Capell\Admin\Tests\Fixtures\Permissions\AuthorWritingPermissions;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\TableName;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

const SHIPPED_FOR_WRITERS = 'fixture.write-articles';

beforeEach(function (): void {
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/author-writing',
        overrides: ['contributes' => [['type' => 'permission', 'class' => AuthorWritingPermissions::class]]],
    ));
    CapellCore::registerManifestPackage($manifest);
    CapellCore::forcePackageInstalled($manifest->name);
});

afterEach(function (): void {
    storeRolesPerSite(false);
});

dataset('role storage for package defaults', ['roles shared by every site' => false, 'roles per site' => true]);

function storeRolesPerSite(bool $perSite): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
}

/** An install from before Administrator received what packages ship for Author and Editor. */
function existingInstallWithPackage(): void
{
    SyncCapellPermissionsAction::run(PermissionSyncMode::Install);
    forgetAdministratorGrant();
}

function forgetAdministratorGrant(): void
{
    Role::findByName('administrator', 'web')->revokePermissionTo(SHIPPED_FOR_WRITERS);
    DB::table(TableName::resolve('admin_permission_default_role_grants'))->where('role_name', 'administrator')->delete();
}

function administratorMayWrite(): bool
{
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    return Role::findByName('administrator', 'web')->hasPermissionTo(SHIPPED_FOR_WRITERS, 'web');
}

it('gives Administrator what a package ships for Author or Editor on a new install', function (bool $perSite): void {
    storeRolesPerSite($perSite);

    expect(SyncCapellPermissionsAction::run(PermissionSyncMode::Install))->toBe([SHIPPED_FOR_WRITERS])
        ->and(administratorMayWrite())->toBeTrue();

    // Installing again changes nothing, for Administrator or for the roles the package named.
    expect(SyncCapellPermissionsAction::run(PermissionSyncMode::Install))->toBe([])
        ->and(administratorMayWrite())->toBeTrue()
        ->and(Role::findByName('editor', 'web')->hasPermissionTo(SHIPPED_FOR_WRITERS, 'web'))->toBeTrue()
        ->and(Role::findByName('author', 'web')->hasPermissionTo(SHIPPED_FOR_WRITERS, 'web'))->toBeTrue();
})->with('role storage for package defaults');

it('gives an existing Administrator role the same once, and says so in the upgrade output', function (bool $perSite): void {
    storeRolesPerSite($perSite);
    existingInstallWithPackage();

    expect(administratorMayWrite())->toBeFalse()
        ->and(SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade))->toBe([SHIPPED_FOR_WRITERS])
        ->and(administratorMayWrite())->toBeTrue();

    $rows = static fn (): array => [
        DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get()->map(static fn (object $row): array => (array) $row)->all(),
        DB::table(TableName::resolve('admin_permission_default_role_grants'))->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
    ];
    $before = $rows();

    expect(SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade))->toBe([])
        ->and($rows())->toEqual($before);

    // An owner takes it away: no later upgrade hands it back.
    Role::findByName('administrator', 'web')->revokePermissionTo(SHIPPED_FOR_WRITERS);

    expect(SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade))->toBe([])
        ->and(administratorMayWrite())->toBeFalse();
})->with('role storage for package defaults');

it('leaves a permission away when the owner took it from both Author and Editor', function (bool $perSite): void {
    storeRolesPerSite($perSite);
    existingInstallWithPackage();
    Role::findByName('author', 'web')->revokePermissionTo(SHIPPED_FOR_WRITERS);

    expect(Role::findByName('editor', 'web')->revokePermissionTo(SHIPPED_FOR_WRITERS))->toBeInstanceOf(Role::class)
        ->and(SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade))->toBe([])
        ->and(administratorMayWrite())->toBeFalse();
})->with('role storage for package defaults');

it('still gives it when only one of the two lost it', function (): void {
    existingInstallWithPackage();
    Role::findByName('author', 'web')->revokePermissionTo(SHIPPED_FOR_WRITERS);

    expect(SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade))->toBe([SHIPPED_FOR_WRITERS]);
});

it('never passes on what an owner added to Author or Editor', function (PermissionSyncMode $mode): void {
    existingInstallWithPackage();
    Role::findByName('editor', 'web')->givePermissionTo(Permission::findOrCreate('Delete:Site', 'web'));

    expect(SyncCapellPermissionsAction::run($mode))->not->toContain('Delete:Site')
        ->and(Role::findByName('administrator', 'web')->hasPermissionTo('Delete:Site', 'web'))->toBeFalse();
})->with([PermissionSyncMode::Upgrade, PermissionSyncMode::Extension]);

it('changes no renamed role, no role of an owner, and no role made for one site', function (): void {
    existingInstallWithPackage();
    $renamed = Role::findByName('administrator', 'web');
    $renamed->forceFill(['name' => 'shop_manager'])->save();
    $own = Role::findOrCreate('content_lead', 'web');
    storeRolesPerSite(true);
    $forOneSite = Role::query()->create(['name' => 'administrator', 'guard_name' => 'web', 'team_id' => Site::factory()->createOne()->getKey()]);

    SyncAddedExtensionPermissionsAction::run(new AddedExtensionsData(['vendor/author-writing' => 0]));

    foreach ([$renamed, $own, $forOneSite] as $role) {
        expect($role->permissions()->where('name', SHIPPED_FOR_WRITERS)->exists())->toBeFalse($role->name);
    }
});

it('gives Administrator what an extension added after the upgrade declares for Author or Editor', function (bool $perSite): void {
    storeRolesPerSite($perSite);
    existingInstallWithPackage();
    DB::table(TableName::resolve('admin_permission_default_grants'))->delete();
    DB::table(TableName::resolve('admin_permission_default_role_grants'))->delete();
    Role::findByName('author', 'web')->revokePermissionTo(SHIPPED_FOR_WRITERS);
    Role::findByName('editor', 'web')->revokePermissionTo(SHIPPED_FOR_WRITERS);

    Permission::findByName(SHIPPED_FOR_WRITERS, 'web')->delete();
    $added = AddedExtensionsData::before([CapellCore::getPackage('vendor/author-writing')]);

    expect(SyncAddedExtensionPermissionsAction::run($added))->toBe(['vendor/author-writing' => ['author', 'editor', 'administrator']])
        ->and(administratorMayWrite())->toBeTrue()
        ->and(SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade))->toBe([]);
})->with('role storage for package defaults');

it('names the permissions Administrator gained in the upgrade and sync output', function (): void {
    $line = 'The Administrator role can now do what Capell and your packages let an Author or Editor do. Added: ' . SHIPPED_FOR_WRITERS . '.';
    existingInstallWithPackage();

    artisanCommand('capell:admin-sync-permissions', ['--mode' => 'upgrade'])->expectsOutput($line)->assertExitCode(0);
    artisanCommand('capell:admin-sync-permissions', ['--mode' => 'upgrade'])->doesntExpectOutput($line)->assertExitCode(0);

    forgetAdministratorGrant();
    $context = new UpgradeContext([], [], []);
    Artisan::swap(Mockery::mock(Kernel::class, ['call' => 0, 'output' => '']));
    resolve(RefreshAdminPanelUpgradeTask::class)->run($context);

    expect($context->takeNotes())->toBe([$line])
        ->and($context->takeNotes())->toBe([]);
});
