<?php

declare(strict_types=1);

namespace Capell\Core\Contracts\Permissions;

use Capell\Core\Models\Site;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\Models\Role as RoleModel;

/**
 * The one place Capell asks about a user's roles. Capell code calls this
 * instead of role methods on the host's User model, so a model without
 * Capell's or Spatie's traits answers "no" rather than failing.
 */
interface UserAccess
{
    /** Whether the user model can hold roles at all. */
    public function managesRoles(?Authenticatable $user): bool;

    /** Holds the installation-wide super-admin role. */
    public function isGlobalAdministrator(?Authenticatable $user): bool;

    /**
     * Holds at least one of the roles in the active permission scope.
     *
     * @param  string|list<string>|Role  $roles
     */
    public function holdsAnyRole(?Authenticatable $user, string|array|Role $roles): bool;

    /**
     * Role names held in the active permission scope.
     *
     * @return list<string>
     */
    public function roleNames(?Authenticatable $user): array;

    /**
     * The stored roles given on this one site, whatever site is active. Empty when the
     * install keeps no role records, as an embedded one does not.
     *
     * @return EloquentCollection<int, RoleModel>
     */
    public function rolesOnSite(?Authenticatable $user, Site $site): EloquentCollection;

    /**
     * Permission names held in the active permission scope, through roles or
     * directly. Null when the user model cannot hold permissions.
     *
     * @return list<string>|null
     */
    public function permissionNames(?Authenticatable $user): ?array;

    /** Whether the user model can hold permissions at all. */
    public function managesPermissions(?Authenticatable $user): bool;

    /**
     * Holds the permission in the active permission scope, through a role or
     * directly. An unknown permission is not held.
     */
    public function hasPermission(?Authenticatable $user, string $permission, ?string $guard = null): bool;

    /**
     * Sites where the user holds a role. By default only the active site
     * counts when roles are site scoped; across all sites lists every one.
     *
     * @return Collection<int, int>
     */
    public function assignedSiteIds(?Authenticatable $user, bool $acrossAllSites = false): Collection;

    /** Gives the role in the active permission scope. */
    public function assign(Authenticatable $user, string|Role $role): void;

    /** Gives the role account-wide, whatever site is active. */
    public function assignGlobally(Authenticatable $user, string|Role $role): void;

    /** Gives the role on one site only. */
    public function assignOnSite(Authenticatable $user, Site $site, string|Role $role): void;
}
