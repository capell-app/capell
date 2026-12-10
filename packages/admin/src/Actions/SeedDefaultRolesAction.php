<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Actions\Shield\ResolveDefaultRolePermissionsAction;
use Capell\Admin\Actions\Users\SeedRolePresetRolesAction;
use Illuminate\Database\Eloquent\Collection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Creates Capell's built-in roles and assigns their permissions: the super admin,
 * who holds every permission for the role guard, and the three default roles every
 * site has, Author, Editor and Administrator (see RolePreset).
 *
 * Safe to run multiple times (uses findOrCreate + syncPermissions).
 * Must be called after AssignPermissionsToRole so permissions exist.
 */
class SeedDefaultRolesAction
{
    use AsFake;
    use AsObject;

    public function handle(): void
    {
        $this->seedPanelUser();
        SeedRolePresetRolesAction::run();
        $this->seedSuperAdmin();
    }

    private function seedPanelUser(): void
    {
        Role::findOrCreate(
            Utils::getPanelUserRoleName(),
            (string) config('auth.defaults.guard', 'web'),
        );
    }

    private function seedSuperAdmin(): void
    {
        $role = Role::findOrCreate('super_admin');

        $role->syncPermissions($this->resolveDefaultPermissions($role));
    }

    /**
     * @param  array<string>  $names
     * @return Collection<int, Permission>
     */
    private function resolve(array $names, string $guardName): Collection
    {
        return Permission::query()
            ->where('guard_name', $guardName)
            ->whereIn('name', $names)
            ->get();
    }

    /**
     * @return Collection<int, Permission>
     */
    private function resolveDefaultPermissions(RoleContract $role): Collection
    {
        $guardName = $role->guard_name ?? (string) config('auth.defaults.guard', 'web');

        return $this->resolve(
            ResolveDefaultRolePermissionsAction::run(
                $role->name,
                $guardName,
            ),
            $guardName,
        );
    }
}
