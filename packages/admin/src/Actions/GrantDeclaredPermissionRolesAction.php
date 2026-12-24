<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\RolePreset;
use Capell\Core\Data\Permissions\PermissionData;
use Capell\Core\Data\Permissions\PermissionSetData;
use Capell\Core\Support\TableName;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Contracts\Role;

/**
 * Grants each declared package permission to its default roles, once.
 *
 * A grant is recorded per permission and guard, so a later sync never hands
 * back a permission an administrator removed, and a key the manifest listed
 * before it was typed still receives its defaults the first time. Only roles
 * that already exist are granted: a package can name a role, not create one.
 * A key already owned by another package is left to that package.
 *
 * A default role created after a permission was first granted (Author, created
 * by an upgrade) never had the chance to receive it, so it is given it once at
 * the next sync. Each role grant is recorded too, so neither a role that existed
 * at the first grant nor one given it this way ever has it handed back.
 *
 * When an extension is added, only a permission nobody was given before goes out, and only to Capell's own default
 * roles. A role an owner made is left alone even when the extension names it.
 *
 * @method static void run(array<string, PermissionSetData> $declared, ?string $guardName = null, PermissionSyncMode $mode = PermissionSyncMode::Install)
 */
class GrantDeclaredPermissionRolesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, PermissionSetData>  $declared  package name => permissions, in package order
     */
    public function handle(array $declared, ?string $guardName = null, PermissionSyncMode $mode = PermissionSyncMode::Install): void
    {
        $guard = $guardName ?? Utils::getFilamentAuthGuard();
        $table = TableName::resolve('admin_permission_default_grants');
        $owners = DB::table($table)->where('guard_name', $guard)->pluck('package', 'permission')->all();
        $grantedAt = DB::table($table)->where('guard_name', $guard)->pluck('granted_at', 'permission')->all();
        $roles = [];

        foreach ($declared as $package => $set) {
            foreach ($set->permissions as $permission) {
                $owner = $owners[$permission->key] ?? null;

                if ($owner !== null) {
                    if ($owner !== $package) {
                        Log::warning('Capell permission declared by two packages; the first owner keeps it.', [
                            'permission' => $permission->key,
                            'owner' => $owner,
                            'package' => $package,
                        ]);

                        continue;
                    }

                    if ($mode !== PermissionSyncMode::Extension) {
                        $this->grantToRolesCreatedSince($permission, $guard, $grantedAt[$permission->key] ?? null, $roles);
                    }

                    continue;
                }

                $this->grant($permission, $guard, $roles, defaultRolesOnly: $mode === PermissionSyncMode::Extension);
                DB::table($table)->insert([
                    'package' => $package,
                    'permission' => $permission->key,
                    'guard_name' => $guard,
                    'granted_at' => now(),
                ]);
                $owners[$permission->key] = $package;
            }
        }
    }

    /** @param array<string, Role|null> $roles */
    private function grant(PermissionData $permission, string $guard, array &$roles, bool $defaultRolesOnly): void
    {
        foreach ($permission->defaultRoles as $roleName) {
            if ($defaultRolesOnly && ! RolePreset::forRoleName($roleName) instanceof RolePreset) {
                continue;
            }

            if (! array_key_exists($roleName, $roles)) {
                $roles[$roleName] = $this->role($roleName, $guard);
            }

            $role = $roles[$roleName];

            if (! $role instanceof Role) {
                continue;
            }

            if (! $role->hasPermissionTo($permission->key, $guard)) {
                $role->givePermissionTo($permission->key);
            }

            $this->recordRoleGrant($permission->key, $guard, $roleName);
        }
    }

    /**
     * Gives an already-granted permission to each default role created after that first grant and not
     * given it since. A role that existed at the first grant is left alone, so a permission an
     * administrator removed from it is never handed back.
     *
     * @param  array<string, Role|null>  $roles
     */
    private function grantToRolesCreatedSince(PermissionData $permission, string $guard, mixed $firstGrantedAt, array &$roles): void
    {
        if ($permission->defaultRoles === [] || ! is_string($firstGrantedAt) || ! Schema::hasTable(TableName::resolve('admin_permission_default_role_grants'))) {
            return;
        }

        $given = DB::table(TableName::resolve('admin_permission_default_role_grants'))
            ->where('permission', $permission->key)
            ->where('guard_name', $guard)
            ->pluck('role_name')
            ->all();

        foreach ($permission->defaultRoles as $roleName) {
            if (in_array($roleName, $given, true)) {
                continue;
            }

            if (! array_key_exists($roleName, $roles)) {
                $roles[$roleName] = $this->role($roleName, $guard);
            }

            $role = $roles[$roleName];
            $createdAt = $role instanceof Model ? $role->getAttribute('created_at') : null;
            if (! $role instanceof Role) {
                continue;
            }

            if (! $createdAt instanceof DateTimeInterface) {
                continue;
            }

            if (Date::parse($firstGrantedAt)->greaterThanOrEqualTo($createdAt)) {
                continue;
            }

            if (! $role->hasPermissionTo($permission->key, $guard)) {
                $role->givePermissionTo($permission->key);
            }

            $this->recordRoleGrant($permission->key, $guard, $roleName);
        }
    }

    /** The role every site shares, never a role of the same name made for one site. */
    private function role(string $name, string $guard): ?Role
    {
        $team = (string) config('permission.column_names.team_foreign_key', 'team_id');
        $roles = Utils::getRoleModel()::query()->where('name', $name)->where('guard_name', $guard)->get();
        $role = $roles->first(static fn (Model $role): bool => ($role->getAttributes()[$team] ?? null) === null);

        return $role instanceof Role ? $role : null;
    }

    private function recordRoleGrant(string $permission, string $guard, string $roleName): void
    {
        $table = TableName::resolve('admin_permission_default_role_grants');

        if (! Schema::hasTable($table)) {
            return;
        }

        DB::table($table)->insertOrIgnore([
            'permission' => $permission,
            'guard_name' => $guard,
            'role_name' => $roleName,
            'granted_at' => now(),
        ]);
    }
}
