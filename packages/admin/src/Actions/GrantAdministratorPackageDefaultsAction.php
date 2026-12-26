<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Permissions\RoleChangeHistory;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Data\Permissions\PermissionSetData;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Role;

/**
 * An Administrator can do everything an Author or Editor can, so the Administrator role
 * receives each permission a package ships for either of them, and each one an upgrade of
 * Capell itself gives them.
 *
 * It copies only what those declare, never what an owner added to those roles, and
 * only while Author or Editor still holds it: a permission an owner took from both stays
 * away. Each grant is recorded, so one removed from Administrator is never handed back.
 * Before the first record, the change log of the Roles screen tells a permission taken from
 * Administrator from one an older release never gave. See RoleChangeHistory.
 *
 * After an extension install it handles the added extensions alone, and only records a permission the site held before.
 *
 * @method static list<string> run(array<string, PermissionSetData> $declared, ?string $guardName = null, ?AddedExtensionsData $added = null)
 */
final class GrantAdministratorPackageDefaultsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, PermissionSetData>  $declared  package name => permissions, in package order
     * @return list<string> the permissions Administrator gained
     */
    public function handle(array $declared, ?string $guardName = null, ?AddedExtensionsData $added = null): array
    {
        $guard = $guardName ?? Utils::getFilamentAuthGuard();
        // Capell's own roles are kept on the default guard, which a panel may not use.
        $ownGuard = $guardName ?? (string) config('auth.defaults.guard', 'web');

        if ($added instanceof AddedExtensionsData) {
            $shipped = $this->shippedForWriters($declared, $guard, $added);
            $createdAt = Utils::getPermissionModel()::query()->where('guard_name', $guard)->whereIn('name', array_keys($shipped))->get()->pluck('created_at', 'name')->all();
            $heldBefore = array_keys(array_filter(
                $shipped,
                static fn (string $package, string $permission): bool => $added->heldBefore($package, $createdAt[$permission] ?? null),
                ARRAY_FILTER_USE_BOTH,
            ));

            return $this->give(array_keys($shipped), $guard, recordOnly: $heldBefore);
        }

        return array_values(array_unique([
            ...$this->give(GrantCapellDefaultRolePermissionsAction::upgradeDefaultsForWriters(), $ownGuard),
            ...$this->give(array_keys($this->shippedForWriters($declared, $guard)), $guard),
        ]));
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $recordOnly  permissions to record without giving them
     * @return list<string> the permissions Administrator gained
     */
    private function give(array $permissions, string $guard, array $recordOnly = []): array
    {
        $roleName = RolePreset::Administrator->roleName();
        $role = $this->role($roleName, $guard);
        $recordTable = TableName::resolve('admin_permission_default_role_grants');

        if (! $role instanceof Role || ! Schema::hasTable($recordTable)) {
            return [];
        }

        $recorded = DB::table($recordTable)->where('guard_name', $guard)->where('role_name', $roleName)->pluck('permission')->all();
        $held = $role->permissions()->pluck('name')->all();
        $heldByWriters = $this->heldByWriters($guard);
        $history = RoleChangeHistory::of($role);
        $createdAt = Utils::getPermissionModel()::query()->where('guard_name', $guard)->whereIn('name', $permissions)->get()->pluck('created_at', 'name')->all();
        $gained = [];

        foreach ($permissions as $permission) {
            if (in_array($permission, $recorded, true)) {
                continue;
            }

            if (! in_array($permission, $heldByWriters, true)) {
                continue;
            }

            if (! in_array($permission, $held, true)
                && ! in_array($permission, $recordOnly, true)
                && ! $history->keepsAway($permission, $createdAt[$permission] ?? null)) {
                $role->givePermissionTo($permission);
                $gained[] = $permission;
            }

            DB::table($recordTable)->insertOrIgnore([
                'permission' => $permission,
                'guard_name' => $guard,
                'role_name' => $roleName,
                'granted_at' => now(),
            ]);
        }

        return $gained;
    }

    /**
     * The permissions packages ship for Author or Editor. A key belongs to the package that
     * declared it first. Where a package names Administrator itself, its own grant applies.
     *
     * @param  array<string, PermissionSetData>  $declared
     * @return array<string, string> permission => the package that declares it
     */
    private function shippedForWriters(array $declared, string $guard, ?AddedExtensionsData $added = null): array
    {
        $owners = DB::table(TableName::resolve('admin_permission_default_grants'))->where('guard_name', $guard)->pluck('package', 'permission')->all();
        $permissions = [];

        if ($added instanceof AddedExtensionsData) {
            $owners += $added->ownedByOthers($declared);
            $declared = array_filter($declared, $added->has(...), ARRAY_FILTER_USE_KEY);
        }

        foreach ($declared as $package => $set) {
            foreach ($set->permissions as $permission) {
                $owners[$permission->key] ??= $package;
                $roles = array_map(RolePreset::forDeclaredName(...), $permission->defaultRoles);

                if ($owners[$permission->key] === $package
                    && (in_array(RolePreset::Author, $roles, true) || in_array(RolePreset::Editor, $roles, true))
                    && ! in_array(RolePreset::Administrator, $roles, true)) {
                    $permissions[$permission->key] = $package;
                }
            }
        }

        return $permissions;
    }

    /** @return list<string> */
    private function heldByWriters(string $guard): array
    {
        $names = [];

        foreach ([RolePreset::Author, RolePreset::Editor] as $writer) {
            array_push($names, ...($this->role($writer->roleName(), $guard)?->permissions()->pluck('name')->all() ?? []));
        }

        return array_values(array_unique($names));
    }

    /** The default role itself, never a role of the same name made for one site. */
    private function role(string $name, string $guard): ?Role
    {
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');
        $roles = Utils::getRoleModel()::query()->where('name', $name)->where('guard_name', $guard)->get();
        $role = $roles->first(static fn (Role $role): bool => ($role->getAttributes()[$team] ?? null) === null);

        return $role instanceof Role ? $role : null;
    }
}
