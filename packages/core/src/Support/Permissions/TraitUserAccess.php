<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Contracts\Permissions\ListsSiteRoles;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Models\Site;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Override;
use Spatie\Permission\Contracts\Role;

/**
 * Answers through the role methods Capell's HasSitePermissions and Spatie's
 * HasRoles traits add to the User model. A model without them holds no roles.
 */
final class TraitUserAccess implements ListsSiteRoles, UserAccess
{
    #[Override]
    public function managesRoles(?Authenticatable $user): bool
    {
        return $user instanceof Authenticatable
            && method_exists($user, 'hasRole')
            && method_exists($user, 'assignRole');
    }

    #[Override]
    public function isGlobalAdministrator(?Authenticatable $user): bool
    {
        if (! $user instanceof Authenticatable) {
            return false;
        }

        if (method_exists($user, 'isGlobalAdmin')) {
            $connection = DB::connection();

            return RequestReadMemo::remember(
                __METHOD__ . serialize([
                    $connection->getName(),
                    $connection->getDatabaseName(),
                    $user::class,
                    $user->getAuthIdentifier(),
                    $this->superAdminRole(),
                ]),
                static fn (): bool => $user->isGlobalAdmin() === true,
            );
        }

        if (! method_exists($user, 'hasRole')) {
            return false;
        }

        $role = $this->superAdminRole();

        return PermissionTeamContext::run(null, fn (): bool => $user->hasRole($role) === true, $user instanceof Model ? $user : null);
    }

    #[Override]
    public function holdsAnyRole(?Authenticatable $user, string|array|Role $roles): bool
    {
        if (! $user instanceof Authenticatable || ! method_exists($user, 'hasRole') || $roles === []) {
            return false;
        }

        return $user->hasRole($roles) === true;
    }

    #[Override]
    public function roleNames(?Authenticatable $user): array
    {
        if (! $user instanceof Authenticatable || ! method_exists($user, 'getRoleNames')) {
            return [];
        }

        return array_values($user->getRoleNames()
            ->filter(fn (mixed $name): bool => is_string($name) && $name !== '')
            ->all());
    }

    #[Override]
    public function rolesOnSite(?Authenticatable $user, Site $site): EloquentCollection
    {
        if (! $user instanceof Authenticatable || ! method_exists($user, 'getRolesForSite')) {
            return new EloquentCollection;
        }

        return $user->getRolesForSite($site);
    }

    #[Override]
    public function permissionNames(?Authenticatable $user): ?array
    {
        if (! $user instanceof Authenticatable || ! method_exists($user, 'getAllPermissions')) {
            return null;
        }

        $names = [];

        foreach ($user->getAllPermissions() as $permission) {
            $names[] = (string) $permission->name;
        }

        return $names;
    }

    #[Override]
    public function managesPermissions(?Authenticatable $user): bool
    {
        return $user instanceof Authenticatable
            && method_exists($user, 'checkPermissionTo')
            && method_exists($user, 'getAllPermissions');
    }

    #[Override]
    public function hasPermission(?Authenticatable $user, string $permission, ?string $guard = null): bool
    {
        if (! $user instanceof Authenticatable || ! method_exists($user, 'checkPermissionTo')) {
            return false;
        }

        return $user->checkPermissionTo($permission, $guard) === true;
    }

    #[Override]
    public function assignedSiteIds(?Authenticatable $user, bool $acrossAllSites = false): Collection
    {
        if (! $user instanceof Authenticatable) {
            return new Collection;
        }

        $siteIds = match (true) {
            $acrossAllSites && method_exists($user, 'getAllAssignedSiteIds') => $user->getAllAssignedSiteIds(),
            method_exists($user, 'getAssignedSiteIds') => $user->getAssignedSiteIds(),
            default => null,
        };

        if (! $siteIds instanceof Collection) {
            return new Collection;
        }

        return $siteIds->map(fn (mixed $id): int => (int) $id)->values();
    }

    #[Override]
    public function assign(Authenticatable $user, string|Role $role): void
    {
        if (method_exists($user, 'assignRole')) {
            $user->assignRole($role);
        }
    }

    #[Override]
    public function assignGlobally(Authenticatable $user, string|Role $role): void
    {
        PermissionTeamContext::run(null, function () use ($user, $role): void {
            $this->assign($user, $role);
        }, $user instanceof Model ? $user : null);
    }

    #[Override]
    public function assignOnSite(Authenticatable $user, Site $site, string|Role $role): void
    {
        if (method_exists($user, 'assignRoleForSite')) {
            $user->assignRoleForSite($site, $role);

            return;
        }

        PermissionTeamContext::run($site->getKey(), function () use ($user, $role): void {
            $this->assign($user, $role);
        }, $user instanceof Model ? $user : null);
    }

    private function superAdminRole(): string
    {
        $configured = config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin'));

        return is_string($configured) && $configured !== '' ? $configured : 'super_admin';
    }
}
