<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\RolePreset;
use Capell\Core\Data\Permissions\PermissionSetData;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Role;

/**
 * An Administrator can do everything an Author or Editor can, so the Administrator role
 * receives each permission a package ships for either of them.
 *
 * It copies only what the package declares, never what an owner added to those roles, and
 * only while Author or Editor still holds it: a permission an owner took from both stays
 * away. Each grant is recorded, so one removed from Administrator is never handed back.
 *
 * @method static list<string> run(array<string, PermissionSetData> $declared, ?string $guardName = null)
 */
final class GrantAdministratorPackageDefaultsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, PermissionSetData>  $declared  package name => permissions, in package order
     * @return list<string> the permissions Administrator gained
     */
    public function handle(array $declared, ?string $guardName = null): array
    {
        $guard = $guardName ?? Utils::getFilamentAuthGuard();
        $roleName = RolePreset::Administrator->roleName();
        $administrator = $this->role($roleName, $guard);
        $recordTable = TableName::resolve('admin_permission_default_role_grants');

        if (! $administrator instanceof Role || ! Schema::hasTable($recordTable)) {
            return [];
        }

        $recorded = DB::table($recordTable)->where('guard_name', $guard)->where('role_name', $roleName)->pluck('permission')->all();
        $held = $administrator->permissions()->pluck('name')->all();
        $heldByWriters = $this->heldByWriters($guard);
        $gained = [];

        foreach ($this->shippedForWriters($declared, $guard) as $permission) {
            if (in_array($permission, $recorded, true)) {
                continue;
            }

            if (! in_array($permission, $heldByWriters, true)) {
                continue;
            }

            if (! in_array($permission, $held, true)) {
                $administrator->givePermissionTo($permission);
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
     * @return list<string>
     */
    private function shippedForWriters(array $declared, string $guard): array
    {
        $owners = DB::table(TableName::resolve('admin_permission_default_grants'))->where('guard_name', $guard)->pluck('package', 'permission')->all();
        $writers = [RolePreset::Author->value, RolePreset::Editor->value];
        $permissions = [];

        foreach ($declared as $package => $set) {
            foreach ($set->permissions as $permission) {
                $owners[$permission->key] ??= $package;

                if ($owners[$permission->key] === $package
                    && array_intersect($writers, $permission->defaultRoles) !== []
                    && ! in_array(RolePreset::Administrator->value, $permission->defaultRoles, true)) {
                    $permissions[] = $permission->key;
                }
            }
        }

        return array_values(array_unique($permissions));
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
