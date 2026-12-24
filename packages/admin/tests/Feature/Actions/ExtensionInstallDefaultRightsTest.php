<?php

declare(strict_types=1);

use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Tests\Fixtures\Permissions\DeclaredReportsPermissions;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\TableName;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    foreach (['author', 'editor', 'administrator'] as $name) {
        Role::findOrCreate($name, 'web');
    }
});

afterEach(function (): void {
    config(['capell.install.mode' => 'standalone']);
    keepExtensionRolesPerSite(false);
});

function keepExtensionRolesPerSite(bool $perSite): void
{
    config(['permission.teams' => $perSite]);
    $registrar = resolve(PermissionRegistrar::class);
    $registrar->teams = $perSite;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
}

/** The package names Editor and Administrator for one permission, and Administrator alone for the other. */
function addReportsExtension(): void
{
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/declared-reports',
        overrides: ['contributes' => [['type' => 'permission', 'class' => DeclaredReportsPermissions::class]]],
    ));
    CapellCore::registerManifestPackage($manifest);
    CapellCore::forcePackageInstalled($manifest->name);

    SyncCapellPermissionsAction::run(PermissionSyncMode::Extension);
}

/** @return list<string> */
function reportRightsOf(RoleContract $role): array
{
    return array_values(array_filter(
        $role->permissions()->orderBy('name')->pluck('name')->all(),
        static fn (mixed $name): bool => is_string($name) && str_starts_with($name, 'fixture.'),
    ));
}

it('gives the default roles what an added extension declares for them, at once', function (bool $perSite): void {
    // Bug caught: an extension added in the admin gave Editors and Administrators nothing until the next upgrade.
    keepExtensionRolesPerSite($perSite);
    addReportsExtension();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe(['fixture.view-reports'])
        ->and(reportRightsOf(Role::findByName('administrator', 'web')))->toBe(['fixture.publish-reports', 'fixture.view-reports'])
        ->and(reportRightsOf(Role::findByName('author', 'web')))->toBe([]);
})->with(['roles shared by every site' => false, 'roles per site' => true]);

it('gives them when the extension is installed from the command line', function (): void {
    // The sync runs in a fresh process; here that process's work runs in this one, against the same database.
    FakeProcessFactory::bind()->push(onRun: static function (): void {
        Artisan::call('capell:admin-sync-permissions', ['--mode' => 'extension', '--no-interaction' => true]);
    });
    CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/declared-reports',
        overrides: ['contributes' => [['type' => 'permission', 'class' => DeclaredReportsPermissions::class]]],
    )));

    artisanCommand('capell:extension-install', ['extension' => 'vendor/declared-reports'])->assertSuccessful();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe(['fixture.view-reports']);
});

it('never gives back a right an owner took away, when the extension is added again or upgraded', function (): void {
    addReportsExtension();
    Role::findByName('editor', 'web')->revokePermissionTo('fixture.view-reports');
    Role::findByName('administrator', 'web')->revokePermissionTo('fixture.publish-reports');

    addReportsExtension();
    SyncCapellPermissionsAction::run(PermissionSyncMode::Upgrade);
    addReportsExtension();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe([])
        ->and(reportRightsOf(Role::findByName('administrator', 'web')))->toBe(['fixture.view-reports']);
});

it('gives nothing for an extension whose rights were given out before', function (): void {
    // Given out before each role grant was recorded, and Editor was made again since.
    foreach (['fixture.view-reports', 'fixture.publish-reports'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        DB::table(TableName::resolve('admin_permission_default_grants'))->insert([
            'package' => 'vendor/declared-reports', 'permission' => $permission, 'guard_name' => 'web', 'granted_at' => now()->subDay(),
        ]);
    }

    addReportsExtension();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe([])
        ->and(reportRightsOf(Role::findByName('administrator', 'web')))->toBe([]);
});

it('leaves a role of the owner alone, even one the extension names', function (): void {
    $own = Role::findOrCreate('content_lead', 'web');
    $named = Role::findOrCreate('reports-auditor', 'web');

    addReportsExtension();

    expect(reportRightsOf($own))->toBe([])->and(reportRightsOf($named))->toBe([]);
});

it('leaves a role alone that one site made under the name of a default role', function (): void {
    Role::findByName('editor', 'web')->delete();
    keepExtensionRolesPerSite(true);
    $forOneSite = Role::query()->create(['name' => 'editor', 'guard_name' => 'web', 'team_id' => Site::factory()->createOne()->getKey()]);
    $default = Role::query()->create(['name' => 'editor', 'guard_name' => 'web', 'team_id' => null]);

    addReportsExtension();

    expect(reportRightsOf($forOneSite))->toBe([])->and(reportRightsOf($default))->toBe(['fixture.view-reports']);
});

it('leaves the roles of a host application alone', function (): void {
    config(['capell.install.mode' => 'embedded']);

    addReportsExtension();

    expect(reportRightsOf(Role::findByName('editor', 'web')))->toBe([])
        ->and(Permission::query()->where('name', 'like', 'fixture.%')->exists())->toBeFalse();
});
