<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Shield;

use Capell\Admin\Enums\RolePreset;
use Capell\Core\Actions\Permissions\ResolveDeclaredPermissionsAction;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Role;

/**
 * The permissions a role holds from packages. Setting it back to Capell's own defaults, or
 * installing again, keeps these, because a package gives them only once. It only ever keeps
 * what the role holds now, and never adds one.
 *
 * A held permission is from a package when:
 * - a package declares it for this role;
 * - a package lists it in its manifest and nothing says which roles it is for; or
 * - it is recorded as given to this role, by a package that may be gone since.
 *
 * Administrator also keeps what Editor or Author holds from a package, so it never ends up
 * allowed less than they are. A package that is switched off counts like any other.
 *
 * @method static list<string> run(Role $role)
 */
final class ResolvePackagePermissionsHeldByRoleAction
{
    use AsFake;
    use AsObject;

    /** @return list<string> */
    public function handle(Role $role): array
    {
        $rolesByPermission = $this->declaredRoles();
        $listed = $this->listedWithoutRoles($rolesByPermission);
        $kept = $this->fromPackages($role, $rolesByPermission, $listed);

        if (RolePreset::forRoleName($role->name) === RolePreset::Administrator) {
            $writers = Role::query()
                ->where('guard_name', $role->guard_name)
                ->whereIn('name', [RolePreset::Author->roleName(), RolePreset::Editor->roleName()])
                ->get();

            foreach ($writers as $writer) {
                $kept = [...$kept, ...array_intersect($this->held($role), $this->fromPackages($writer, $rolesByPermission, $listed))];
            }
        }

        return array_values(array_unique($kept));
    }

    /**
     * @param  array<string, list<string>>  $rolesByPermission
     * @param  list<string>  $listed
     * @return list<string>
     */
    private function fromPackages(Role $role, array $rolesByPermission, array $listed): array
    {
        // A package names a default role by its shipped name, which the site may have changed.
        $names = array_filter([$role->name, RolePreset::forRoleName($role->name)?->value]);
        $table = TableName::resolve('admin_permission_default_role_grants');
        $recorded = Schema::hasTable($table)
            ? DB::table($table)->where('guard_name', $role->guard_name)->whereIn('role_name', $names)->pluck('permission')->all()
            : [];

        return array_values(array_filter(
            $this->held($role),
            static fn (string $permission): bool => array_intersect($names, $rolesByPermission[$permission] ?? []) !== []
                || in_array($permission, $listed, true)
                || in_array($permission, $recorded, true),
        ));
    }

    /** @return array<string, list<string>> permission => the roles packages declare it for, which may be none */
    private function declaredRoles(): array
    {
        $roles = [];

        foreach (ResolveDeclaredPermissionsAction::run(includeDisabled: true) as $set) {
            foreach ($set->permissions as $permission) {
                $roles[$permission->key] = [...$roles[$permission->key] ?? [], ...$permission->defaultRoles];
            }
        }

        return $roles;
    }

    /**
     * @param  array<string, list<string>>  $rolesByPermission
     * @return list<string>
     */
    private function listedWithoutRoles(array $rolesByPermission): array
    {
        $listed = [];

        foreach (CapellCore::getPackages(withoutCore: false) as $package) {
            array_push($listed, ...$package->manifest->permissions ?? $package->permissions);
        }

        return array_values(array_diff($listed, array_keys($rolesByPermission)));
    }

    /** @return list<string> */
    private function held(Role $role): array
    {
        return array_values(array_map(strval(...), $role->permissions()->pluck('name')->all()));
    }
}
