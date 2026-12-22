<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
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

        foreach ($this->rolePermissionMap($mode, $guard) as $roleKey => $permissionNames) {
            $role = Role::findOrCreate($this->roleName($roleKey), $guard);

            foreach ($permissionNames as $permissionName) {
                if (! $role->hasPermissionTo($permissionName, $guard)) {
                    $role->givePermissionTo($permissionName);
                }
            }
        }

        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @return list<string> */
    private static function pageUrlPermissions(): array
    {
        return array_map(ResourceEnum::PageUrl->permission(...), ['view_any', 'view', 'create', 'update']);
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

        foreach (['author', 'editor'] as $writer) {
            $rolePermissionMap[$writer] = [...$rolePermissionMap[$writer], ...$pageUrlPermissions];
        }

        return array_map(
            fn (array $permissionNames): array => array_values(array_unique($permissionNames)),
            $rolePermissionMap,
        );
    }
}
