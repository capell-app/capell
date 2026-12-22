<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Permissions;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\TraitUserAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Spatie\Permission\Contracts\Role;

/** An application's own UserAccess with exactly the methods Core 1.0.97 asked for. Never add one here. */
final readonly class ApplicationUserAccess implements UserAccess
{
    public function __construct(private TraitUserAccess $access) {}

    public function managesRoles(?Authenticatable $user): bool
    {
        return $this->access->managesRoles($user);
    }

    public function isGlobalAdministrator(?Authenticatable $user): bool
    {
        return $this->access->isGlobalAdministrator($user);
    }

    public function holdsAnyRole(?Authenticatable $user, string|array|Role $roles): bool
    {
        return $this->access->holdsAnyRole($user, $roles);
    }

    public function roleNames(?Authenticatable $user): array
    {
        return $this->access->roleNames($user);
    }

    public function permissionNames(?Authenticatable $user): ?array
    {
        return $this->access->permissionNames($user);
    }

    public function managesPermissions(?Authenticatable $user): bool
    {
        return $this->access->managesPermissions($user);
    }

    public function hasPermission(?Authenticatable $user, string $permission, ?string $guard = null): bool
    {
        return $this->access->hasPermission($user, $permission, $guard);
    }

    public function assignedSiteIds(?Authenticatable $user, bool $acrossAllSites = false): Collection
    {
        return $this->access->assignedSiteIds($user, $acrossAllSites);
    }

    public function assign(Authenticatable $user, string|Role $role): void
    {
        $this->access->assign($user, $role);
    }

    public function assignGlobally(Authenticatable $user, string|Role $role): void
    {
        $this->access->assignGlobally($user, $role);
    }

    public function assignOnSite(Authenticatable $user, Site $site, string|Role $role): void
    {
        $this->access->assignOnSite($user, $site, $role);
    }
}
