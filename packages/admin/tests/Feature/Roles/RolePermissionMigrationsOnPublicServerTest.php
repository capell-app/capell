<?php

declare(strict_types=1);

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Core\Data\Runtime\RuntimeRoleSelectionData;
use Capell\Core\Exceptions\RuntimeRoleMisconfiguredException;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

const NEEDS_THE_ADMIN = [
    '2026_11_13_000002_clear_unused_default_roles',
    '2026_11_14_000001_grant_publish_page_where_update_page_is_granted',
    '2026_11_14_000002_keep_a_new_author_role_without_publish',
];

/** Skips too, but the permission it gives no longer does anything, so nothing is lost. */
const SKIPS_WITHOUT_LOSS = '2026_12_10_000001_grant_recently_deleted_where_restore_page_is_granted';

/** What the migrator sees on a server with this role: only the full graph starts Filament Shield. */
function onServerWithRole(string $role): void
{
    $selection = RuntimeRoleSelectionData::fromConfiguredValue($role);
    app()->instance(RuntimeRoleSelectionData::class, $selection);
    app()->instance(RuntimeRoleResolver::class, new RuntimeRoleResolver($selection));

    if ($role === 'public') {
        app()->offsetUnset('filament-shield');
    }
}

function migrateAgain(string $migration): void
{
    DB::table('migrations')->where('migration', $migration)->delete();
    resolve('migrator')->run([dirname(__DIR__, 3) . '/database/migrations/' . $migration . '.php']);
}

function isRecordedAsRun(string $migration): bool
{
    return DB::table('migrations')->where('migration', $migration)->exists();
}

function roleThatUpdatesPages(): Role
{
    $role = Role::query()->firstOrCreate(['name' => 'contributor', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate(ResourceEnum::Page->permission('update'), 'web'));

    return $role;
}

it('stops on a public server instead of recording a role migration that did nothing', function (string $migration): void {
    roleThatUpdatesPages();
    onServerWithRole('public');

    expect(fn () => migrateAgain($migration))
        ->toThrow(RuntimeRoleMisconfiguredException::class, $migration)
        ->and(isRecordedAsRun($migration))->toBeFalse()
        ->and(RuntimeRoleMisconfiguredException::roleMigrationNeedsAdmin($migration)->getMessage())
        ->toContain('CAPELL_RUNTIME_ROLE=combined php artisan capell:upgrade --force --no-interaction');
})->with(NEEDS_THE_ADMIN);

it('gives the permission when migrate then runs with the admin', function (string $role): void {
    $migration = '2026_11_14_000001_grant_publish_page_where_update_page_is_granted';
    $contributor = roleThatUpdatesPages();
    Permission::query()->where('name', CapellPermission::PublishPage->name())->delete();
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    onServerWithRole($role);

    migrateAgain($migration);

    expect($contributor->fresh()?->hasPermissionTo(CapellPermission::PublishPage->name(), 'web'))->toBeTrue()
        ->and(isRecordedAsRun($migration))->toBeTrue();
})->with(['combined', 'authoring']);

it('lets a public server migrate a site where no role holds a permission yet', function (string $migration): void {
    DB::table(config('permission.table_names.role_has_permissions'))->delete();
    onServerWithRole('public');

    migrateAgain($migration);

    expect(isRecordedAsRun($migration))->toBeTrue();
})->with(NEEDS_THE_ADMIN);

it('does not stop for a migration whose permission no longer does anything', function (): void {
    roleThatUpdatesPages();
    onServerWithRole('public');

    migrateAgain(SKIPS_WITHOUT_LOSS);

    expect(isRecordedAsRun(SKIPS_WITHOUT_LOSS))->toBeTrue();
});

it('knows every migration that does nothing without Filament Shield', function (): void {
    // A new one must build its permission names without Shield, so it can run on any server.
    $skipping = collect(glob(dirname(__DIR__, 4) . '/*/database/migrations/*.php') ?: [])
        ->filter(static fn (string $file): bool => str_contains((string) file_get_contents($file), 'filament-shield'))
        ->map(static fn (string $file): string => basename($file, '.php'))
        ->values()
        ->all();

    expect($skipping)->toEqualCanonicalizing([...NEEDS_THE_ADMIN, SKIPS_WITHOUT_LOSS]);
});
