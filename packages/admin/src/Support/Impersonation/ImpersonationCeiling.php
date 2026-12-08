<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Impersonation;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\PermissionRegistrar;

/**
 * Decides whether an actor may assume a target's session without gaining any
 * authority the actor does not already hold.
 *
 * An impersonated session carries every right the target holds in every site
 * team, so the target must sit entirely inside the actor's ceiling: each site
 * the target belongs to must be one the actor can access, and in each of those
 * contexts (and account-wide) the target may hold no permission the actor lacks.
 *
 * Bound per request: the Users table asks once per row, and the actor's own
 * permissions are read once for all of them.
 */
final class ImpersonationCeiling
{
    /** @var array<string, array<int|string, array<string, true>>> */
    private array $actorPermissions = [];

    /** @var array<string, bool> */
    private array $superAdmins = [];

    public function permits(Authenticatable $actor, Authenticatable $target): bool
    {
        if (! $actor instanceof Model || ! $target instanceof Model) {
            return false;
        }

        // Only the super admin role held account-wide is above every ceiling: it
        // passes every permission check, so no target can exceed it. This asks
        // for that role itself, not for unrestricted site access, so a later
        // change to what site access calls global cannot open the ceiling.
        if ($this->isSuperAdmin($actor)) {
            return true;
        }

        $access = SiteAccess::forActor($actor, true);

        if (! method_exists($target, 'getAllAssignedSiteIds')) {
            return false;
        }

        $siteIds = array_map(intval(...), resolve(UserAccess::class)->assignedSiteIds($target, acrossAllSites: true)->all());

        foreach ($siteIds as $siteId) {
            if (! $access->canSiteId($siteId)) {
                return false;
            }
        }

        // Without site teams every permission lives in the one account-wide context.
        if (! resolve(PermissionRegistrar::class)->teams) {
            $siteIds = [];
        }

        $targetGlobal = $this->permissionNames($target, null);

        if ($targetGlobal === null) {
            return false;
        }

        $actorGlobal = $this->actorPermissionNames($actor, null);

        if (array_diff_key($targetGlobal, $actorGlobal) !== []) {
            return false;
        }

        foreach ($siteIds as $siteId) {
            $held = $this->permissionNames($target, $siteId);

            // Null marks a super admin role, which bypasses every permission check.
            if ($held === null || array_diff_key($held, $this->actorPermissionNames($actor, $siteId) + $actorGlobal) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Permission names an actor holds in one team plus those held account-wide,
     * or null when the actor is a super admin and so holds every permission.
     *
     * @return array<string, true>|null
     */
    public function heldPermissionNames(Authenticatable $actor, ?int $teamId): ?array
    {
        if (! $actor instanceof Model || $this->isSuperAdmin($actor)) {
            return $actor instanceof Model ? null : [];
        }

        $global = $this->actorPermissionNames($actor, null);

        if ($teamId === null || ! resolve(PermissionRegistrar::class)->teams) {
            return $global;
        }

        $held = $this->permissionNames($actor, $teamId);

        return $held === null ? null : $held + $global;
    }

    /** @return array<string, true> */
    private function actorPermissionNames(Model $actor, ?int $teamId): array
    {
        $key = $actor->getMorphClass() . ':' . $actor->getKey();
        $team = $teamId === null ? '' : (string) $teamId;

        return $this->actorPermissions[$key][$team] ??= $this->permissionNames($actor, $teamId) ?? [];
    }

    /**
     * Permission names the user holds in one team, directly and through roles,
     * or null when the user holds the super admin role there or cannot be read.
     *
     * @return array<string, true>|null
     */
    private function permissionNames(Model $user, ?int $teamId): ?array
    {
        return PermissionTeamContext::run($teamId, function () use ($user): ?array {
            $access = resolve(UserAccess::class);

            if (! $user instanceof Authenticatable || ! $access->managesPermissions($user) || ! $access->managesRoles($user)) {
                return null;
            }

            // Loaded here, inside the team, because these models come from a table
            // query and Capell refuses lazy loading.
            $user->load(['roles.permissions', 'permissions']);

            if ($access->holdsAnyRole($user, $this->superAdminRole())) {
                return null;
            }

            return array_fill_keys($access->permissionNames($user) ?? [], true);
        }, $user);
    }

    private function isSuperAdmin(Model $user): bool
    {
        return $this->superAdmins[$user->getMorphClass() . ':' . $user->getKey()] ??= PermissionTeamContext::run(null, function () use ($user): bool {
            $access = resolve(UserAccess::class);

            if (! $user instanceof Authenticatable || ! $access->managesRoles($user)) {
                return false;
            }

            $user->load('roles');

            return $access->holdsAnyRole($user, $this->superAdminRole());
        }, $user);
    }

    private function superAdminRole(): string
    {
        $configured = config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin'));

        return is_string($configured) && $configured !== '' ? $configured : 'super_admin';
    }
}
