<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Permissions\RoleChangeHistory;
use Capell\Core\Support\TableName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class GrantCapellDefaultRolePermissionsAction
{
    use AsFake;
    use AsObject;
    use ResolvesShieldPermission;

    /**
     * What an upgrade gives Author or Editor, which Administrator then receives too.
     *
     * @return list<string>
     */
    public static function upgradeDefaultsForWriters(): array
    {
        $permissions = self::pageUrlPermissions();

        foreach (CapellPermission::cases() as $permission) {
            if (array_intersect(['author', 'editor'], $permission->upgradeRoles()) !== []) {
                $permissions[] = $permission->name();
            }
        }

        return $permissions;
    }

    public function handle(PermissionSyncMode $mode): void
    {
        $guard = config('auth.defaults.guard', 'web');

        AssignPermissionsToRole::run(
            resources: [ResourceEnum::PageUrl, ResourceEnum::Theme, ResourceEnum::Blueprint, ResourceEnum::Language, ResourceEnum::Activity, ResourceEnum::BlockTemplate],
            pages: [PageEnum::DashboardTools],
            guardName: $guard,
        );

        // A default role the site never had is created holding its whole default list. This comes first:
        // the grants below would otherwise create it with only the few permissions an upgrade adds.
        if ($mode === PermissionSyncMode::Upgrade) {
            // Copying pages joined the default roles later. A site that is already set up keeps its roles as they
            // are, and a role made for it now must not copy where its Administrator cannot.
            SeedRolePresetRolesAction::run(syncExisting: false, without: [ResourceEnum::Page->permission('replicate')]);
        }

        foreach ($this->rolePermissionMap($mode, $guard) as $roleKey => $permissionNames) {
            $role = Role::findOrCreate($this->roleName($roleKey), $guard);

            $missing = array_values(array_filter($permissionNames, static fn (string $name): bool => ! $role->hasPermissionTo($name, $guard)));

            // The super admin always holds everything. The other default roles stay as the site set them: a permission
            // given before, or taken away on the Roles screen, is not given again.
            if ($missing !== [] && $mode === PermissionSyncMode::Upgrade && $roleKey !== 'super_admin') {
                $history = RoleChangeHistory::of($role);
                $given = $this->recorded($role);
                $createdAt = Permission::query()->where('guard_name', $guard)->whereIn('name', $missing)->get()->pluck('created_at', 'name')->all();
                $missing = array_filter($missing, static fn (string $name): bool => ! in_array($name, $given, true) && ! $history->keepsAway($name, $createdAt[$name] ?? null));
            }

            foreach ($missing as $permissionName) {
                $role->givePermissionTo($permissionName);
            }
        }

        $this->recordGiven();

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Notes what an upgrade would give each default role, so that none is given what it had once and lost since. */
    public function recordGiven(): void
    {
        $table = TableName::resolve('admin_permission_default_role_grants');
        $guard = (string) config('auth.defaults.guard', 'web');

        if (! Schema::hasTable($table)) {
            return;
        }

        foreach (Arr::except($this->rolePermissionMap(PermissionSyncMode::Upgrade, $guard), 'super_admin') as $roleKey => $permissionNames) {
            DB::table($table)->insertOrIgnore(array_map(fn (string $name): array => [
                'permission' => $name,
                'guard_name' => $guard,
                'role_name' => $this->roleName($roleKey),
                'granted_at' => now(),
            ], $permissionNames));
        }
    }

    /**
     * Forgets the note for each of Capell's own permissions the site no longer has, before an upgrade makes them again,
     * so that a default role is given its own once more. Where the role's changes say it was taken away, or no longer go
     * back far enough to tell, the note stays: it is all that is left to say so. Notes only an extension makes stay too.
     */
    public function forgetLostPermissions(): void
    {
        $table = TableName::resolve('admin_permission_default_role_grants');
        $guard = (string) config('auth.defaults.guard', 'web');

        if (! Schema::hasTable($table)) {
            return;
        }

        $given = Arr::except($this->rolePermissionMap(PermissionSyncMode::Upgrade, $guard), 'super_admin');
        $names = array_values(array_unique([...array_merge(...array_values($given)), ...self::pageUrlPermissions()]));
        $held = Permission::query()->where('guard_name', $guard)->whereIn('name', $names)->pluck('name')->all();
        $lost = array_values(array_diff($names, $held));

        if ($lost === []) {
            return;
        }

        $registrar = resolve(PermissionRegistrar::class);

        foreach (array_keys($given) as $roleKey) {
            $role = Role::query()
                ->where('name', $this->roleName($roleKey))
                ->where('guard_name', $guard)
                // With roles kept per site, one site's own role of this name is not the default role.
                ->when($registrar->teams, fn (Builder $query): Builder => $query->whereNull($registrar->teamsKey))
                ->first();

            if (! $role instanceof Role) {
                continue;
            }

            $history = RoleChangeHistory::of($role);
            $forgotten = array_values(array_filter($lost, static fn (string $name): bool => ! $history->keepsAway($name, null)));

            DB::table($table)->where('guard_name', $guard)->where('role_name', $role->name)->whereIn('permission', $forgotten)->delete();
        }
    }

    /** @return list<string> */
    private static function pageUrlPermissions(): array
    {
        return array_map(ResourceEnum::PageUrl->permission(...), ['view_any', 'view', 'create', 'update']);
    }

    /** @return list<string> */
    private function recorded(RoleContract $role): array
    {
        $table = TableName::resolve('admin_permission_default_role_grants');

        return Schema::hasTable($table)
            ? array_values(DB::table($table)->where('guard_name', $role->guard_name)->where('role_name', $role->name)->pluck('permission')->map(strval(...))->all())
            : [];
    }

    /** The configured name of a `capell.roles` key, so a host that renames a role keeps its permissions. */
    private function roleName(string $roleKey): string
    {
        $configured = config('capell.roles.' . $roleKey);

        return is_string($configured) && $configured !== '' ? $configured : $roleKey;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function rolePermissionMap(PermissionSyncMode $mode, string $guardName): array
    {
        $rolePermissionMap = [
            'author' => [],
            'editor' => [],
            'administrator' => [],
            'super_admin' => [],
        ];

        foreach (CapellPermission::cases() as $permission) {
            $roleNames = $mode === PermissionSyncMode::Install
                ? $permission->installRoles()
                : $permission->upgradeRoles();

            foreach ($roleNames as $roleName) {
                $rolePermissionMap[$roleName][] = $permission->name();
            }
        }

        $rolePermissionMap['administrator'] = [
            ...$rolePermissionMap['administrator'],
            // Site-wide figures are for the people who run the site, not editors.
            self::permission('view', class_basename(PageEnum::DashboardTools->value)),
            // The Redirects sidebar entry and the redirect policy ask for this one; Authors and Editors do not hold it.
            ResourceEnum::PageUrl->permission('delete'),
        ];

        $pageUrlPermissions = self::pageUrlPermissions();

        if ($mode === PermissionSyncMode::Upgrade) {
            $existingPageUrlPermissions = Permission::query()
                ->where('guard_name', $guardName)
                ->whereIn('name', $pageUrlPermissions)
                ->pluck('name')
                ->all();

            $pageUrlPermissions = $existingPageUrlPermissions;
        }

        // Every release that shipped Author gave it the page addresses, so an Author role without them was
        // changed by the site and an upgrade leaves it alone. Early releases shipped Editor without them.
        foreach ($mode === PermissionSyncMode::Upgrade ? ['editor'] : ['author', 'editor'] as $writer) {
            $rolePermissionMap[$writer] = [...$rolePermissionMap[$writer], ...$pageUrlPermissions];
        }

        return array_map(
            fn (array $permissionNames): array => array_values(array_unique($permissionNames)),
            $rolePermissionMap,
        );
    }
}
