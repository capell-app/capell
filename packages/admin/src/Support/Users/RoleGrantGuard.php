<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

/**
 * Nobody can hand out more than they hold: granting a role requires holding
 * every permission the role carries at the moment of granting. A role later
 * widened on the Roles screen is therefore re-checked on every grant.
 */
class RoleGrantGuard
{
    /**
     * The roles among these the actor may give or take away on one site.
     *
     * @param  Collection<int, Role>  $roles
     * @return Collection<int, Role>
     */
    public function grantableOnSite(Authenticatable $actor, Site $site, Collection $roles): Collection
    {
        return PermissionTeamContext::run(
            $site->getKey(),
            fn (): Collection => $roles->filter(fn (Role $role): bool => $this->canGrant($actor, $role)),
            $actor,
        );
    }

    public function canGrant(Authenticatable $actor, Role $role): bool
    {
        $access = resolve(UserAccess::class);

        if ($access->isGlobalAdministrator($actor)) {
            return true;
        }

        if (! $access->managesPermissions($actor)) {
            return false;
        }

        foreach ($role->permissions()->pluck('name') as $permissionName) {
            if (! $access->hasPermission($actor, (string) $permissionName, $role->guard_name)) {
                return false;
            }
        }

        return true;
    }
}
