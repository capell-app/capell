<?php

declare(strict_types=1);

use Capell\Admin\Actions\EnsureCapellPermissionsAction;
use Capell\Admin\Actions\Shield\ResetRoleToDefaultPermissionsAction;
use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Tests\Fixtures\Permissions\EditorOnlyPermissions;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** In a package's plain list, which names no roles, as HTML Cache lists its own. */
const LISTED = 'capell-html-cache.view';
const FOR_EDITOR = 'fixture.for-editor';
const FOR_NOBODY = 'fixture.for-nobody';
/** From a package that is no longer on the site at all. */
const REMOVED_PACKAGE = 'gone.manage';
const ADDED_BY_HAND = 'owner.added';

beforeEach(function (): void {
    EnsureCapellPermissionsAction::run();
    SeedRolePresetRolesAction::run();

    $named = CapellManifestData::fromArray(capellManifestV3Array(name: 'vendor/named-roles', overrides: [
        'permissions' => [FOR_EDITOR, FOR_NOBODY],
        'contributes' => [['type' => 'permission', 'class' => EditorOnlyPermissions::class]],
    ]));
    $plain = CapellManifestData::fromArray(capellManifestV3Array(name: 'vendor/plain-list', overrides: ['permissions' => [LISTED]]));

    foreach ([$named, $plain] as $manifest) {
        CapellCore::registerManifestPackage($manifest);
        CapellCore::forcePackageInstalled($manifest->name);
    }

    foreach ([LISTED, FOR_EDITOR, FOR_NOBODY, REMOVED_PACKAGE, ADDED_BY_HAND] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }
});

function recordPackageGrant(string $permission, ?string $role): void
{
    DB::table(TableName::resolve('admin_permission_default_grants'))->insertOrIgnore(['package' => 'vendor/gone', 'permission' => $permission, 'guard_name' => 'web', 'granted_at' => now()]);

    if ($role !== null) {
        DB::table(TableName::resolve('admin_permission_default_role_grants'))->insertOrIgnore(['permission' => $permission, 'guard_name' => 'web', 'role_name' => $role, 'granted_at' => now()]);
    }
}

dataset('ways back to the defaults', [
    'reset' => [ResetRoleToDefaultPermissionsAction::run(...)],
    'installing again' => [fn (Role $role): mixed => SeedRolePresetRolesAction::run(syncExisting: true)],
]);

it('keeps or drops what a default role holds beyond its own defaults', function (Closure $restore, string $role, string $permission, bool $kept, array $alsoHeldBy = [], ?Closure $given = null): void {
    foreach ([$role, ...$alsoHeldBy] as $holder) {
        Role::findByName($holder, 'web')->givePermissionTo($permission);
    }

    $given instanceof Closure && $given();
    $restore(Role::findByName($role, 'web'));

    expect(Role::findByName($role, 'web')->permissions()->where('name', $permission)->exists())->toBe($kept);
})->with('ways back to the defaults')->with([
    'a: declared for this role' => ['editor', FOR_EDITOR, true],
    'a: declared for this role by a package switched off now' => ['editor', FOR_EDITOR, true, [], fn () => CapellCore::forcePackageInstalled('vendor/named-roles', false)],
    'b: listed without roles' => ['editor', LISTED, true],
    'b: listed without roles, on Administrator' => ['administrator', LISTED, true],
    'b: listed without roles by a package switched off now' => ['editor', LISTED, true, [], fn () => CapellCore::forcePackageInstalled('vendor/plain-list', false)],
    'c: recorded for this role by a removed package' => ['author', REMOVED_PACKAGE, true, [], fn () => recordPackageGrant(REMOVED_PACKAGE, 'author')],
    'c: recorded for another role only' => ['author', REMOVED_PACKAGE, false, [], fn () => recordPackageGrant(REMOVED_PACKAGE, 'editor')],
    'c: recorded without a role' => ['author', REMOVED_PACKAGE, false, [], fn () => recordPackageGrant(REMOVED_PACKAGE, null)],
    'd: Administrator, while Editor holds it from a package' => ['administrator', FOR_EDITOR, true, ['editor']],
    'd: Administrator, while Editor holds it from a removed package' => ['administrator', REMOVED_PACKAGE, true, ['editor'], fn () => recordPackageGrant(REMOVED_PACKAGE, 'editor')],
    'd: Administrator, when Editor no longer holds it' => ['administrator', FOR_EDITOR, false],
    'd: Administrator, while Editor holds it only by hand' => ['administrator', ADDED_BY_HAND, false, ['editor']],
    'by hand: declared for another role' => ['author', FOR_EDITOR, false],
    'by hand: declared for no role' => ['author', FOR_NOBODY, false],
    'by hand: from no package' => ['author', ADDED_BY_HAND, false],
]);

it('never adds a package permission the role does not hold', function (Closure $restore, string $role): void {
    recordPackageGrant(REMOVED_PACKAGE, $role);

    // The others hold everything; this role holds none of it.
    foreach (array_diff(['author', 'editor', 'administrator'], [$role]) as $other) {
        Role::findByName($other, 'web')->givePermissionTo([LISTED, FOR_EDITOR, FOR_NOBODY, REMOVED_PACKAGE, ADDED_BY_HAND]);
    }

    $before = Role::findByName($role, 'web')->permissions()->pluck('name')->sort()->values()->all();
    $restore(Role::findByName($role, 'web'));

    expect(Role::findByName($role, 'web')->permissions()->pluck('name')->sort()->values()->all())->toBe($before);
})->with('ways back to the defaults')->with(['author', 'editor', 'administrator']);
