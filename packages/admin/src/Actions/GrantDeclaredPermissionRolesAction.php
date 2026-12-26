<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Permissions\RoleChangeHistory;
use Capell\Core\Data\Permissions\AddedExtensionsData;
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
 * Where nothing is recorded, the change log of the Roles screen decides: a permission taken
 * from a role there is recorded and not given. See RoleChangeHistory.
 *
 * When extensions are added, only those give anything, only what the site did not hold before, and only to Capell's
 * own default roles. A role an owner made is left alone even when the extension names it.
 *
 * @method static array<string, list<string>> run(array<string, PermissionSetData> $declared, ?string $guardName = null, ?AddedExtensionsData $added = null)
 */
class GrantDeclaredPermissionRolesAction
{
    use AsFake;
    use AsObject;

    /** @var array<string, RoleChangeHistory> read once per run */
    private array $histories = [];

    /**
     * @param  array<string, PermissionSetData>  $declared  package name => permissions, in package order
     * @param  AddedExtensionsData|null  $added  the extensions just added, or null to handle every package
     * @return array<string, list<string>> package name => default roles that gained a permission of it
     */
    public function handle(array $declared, ?string $guardName = null, ?AddedExtensionsData $added = null): array
    {
        $this->histories = [];
        $guard = $guardName ?? Utils::getFilamentAuthGuard();
        $table = TableName::resolve('admin_permission_default_grants');
        $owners = DB::table($table)->where('guard_name', $guard)->pluck('package', 'permission')->all();
        $grantedAt = DB::table($table)->where('guard_name', $guard)->pluck('granted_at', 'permission')->all();
        $createdAt = Utils::getPermissionModel()::query()->where('guard_name', $guard)->get()->pluck('created_at', 'name')->all();
        $roles = [];
        $gained = [];

        if ($added instanceof AddedExtensionsData) {
            $owners += $added->ownedByOthers($declared);
            $declared = array_filter($declared, $added->has(...), ARRAY_FILTER_USE_KEY);
        }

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

                    if (! $added instanceof AddedExtensionsData) {
                        $this->grantToRolesCreatedSince($permission, $guard, $grantedAt[$permission->key] ?? null, $createdAt[$permission->key] ?? null, $roles);
                    }

                    continue;
                }

                $given = $this->grant(
                    $permission,
                    $guard,
                    $createdAt[$permission->key] ?? null,
                    $roles,
                    defaultRolesOnly: $added instanceof AddedExtensionsData,
                    recordOnly: $added instanceof AddedExtensionsData && $added->heldBefore($package, $createdAt[$permission->key] ?? null),
                );

                if ($given !== []) {
                    $gained[$package] = array_values(array_unique([...$gained[$package] ?? [], ...$given]));
                }

                DB::table($table)->insert([
                    'package' => $package,
                    'permission' => $permission->key,
                    'guard_name' => $guard,
                    'granted_at' => now(),
                ]);
                $owners[$permission->key] = $package;
            }
        }

        return $gained;
    }

    /**
     * @param  array<string, Role|null>  $roles
     * @return list<string> the default roles that gained the permission
     */
    private function grant(PermissionData $permission, string $guard, mixed $createdAt, array &$roles, bool $defaultRolesOnly, bool $recordOnly): array
    {
        $gained = [];

        foreach ($permission->defaultRoles as $declaredName) {
            $preset = RolePreset::forDeclaredName($declaredName);

            if ($defaultRolesOnly && ! $preset instanceof RolePreset) {
                continue;
            }

            $roleName = $preset?->roleName() ?? $declaredName;

            if (! array_key_exists($roleName, $roles)) {
                $roles[$roleName] = $this->role($roleName, $guard);
            }

            $role = $roles[$roleName];

            if (! $role instanceof Role) {
                continue;
            }

            if (! $recordOnly && ! $role->hasPermissionTo($permission->key, $guard) && ! $this->history($role)->keepsAway($permission->key, $createdAt)) {
                $role->givePermissionTo($permission->key);

                if ($preset instanceof RolePreset) {
                    $gained[] = $preset->value;
                }
            }

            $this->recordRoleGrant($permission->key, $guard, $roleName);
        }

        return $gained;
    }

    /**
     * Gives an already-granted permission to each default role created after that first grant and not
     * given it since. A role that existed at the first grant is left alone, so a permission an
     * administrator removed from it is never handed back. What the earlier Roles screen dropped
     * by itself, without a tick box, is given back once.
     *
     * @param  array<string, Role|null>  $roles
     */
    private function grantToRolesCreatedSince(PermissionData $permission, string $guard, mixed $firstGrantedAt, mixed $permissionCreatedAt, array &$roles): void
    {
        if ($permission->defaultRoles === [] || ! is_string($firstGrantedAt) || ! Schema::hasTable(TableName::resolve('admin_permission_default_role_grants'))) {
            return;
        }

        $given = DB::table(TableName::resolve('admin_permission_default_role_grants'))
            ->where('permission', $permission->key)
            ->where('guard_name', $guard)
            ->pluck('role_name')
            ->all();

        foreach ($permission->defaultRoles as $declaredName) {
            $roleName = RolePreset::forDeclaredName($declaredName)?->roleName() ?? $declaredName;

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

            // A role from before the first grant had its turn then, unless the earlier Roles screen dropped it by itself.
            if (! $this->history($role)->droppedByItself($permission->key)) {
                if (! $createdAt instanceof DateTimeInterface) {
                    continue;
                }

                if (Date::parse($firstGrantedAt)->greaterThanOrEqualTo($createdAt)) {
                    continue;
                }
            }

            if (! $role->hasPermissionTo($permission->key, $guard) && ! $this->history($role)->keepsAway($permission->key, $permissionCreatedAt)) {
                $role->givePermissionTo($permission->key);
            }

            $this->recordRoleGrant($permission->key, $guard, $roleName);
        }
    }

    private function history(Role $role): RoleChangeHistory
    {
        return $this->histories[(string) $role->getKey()] ??= RoleChangeHistory::of($role);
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
