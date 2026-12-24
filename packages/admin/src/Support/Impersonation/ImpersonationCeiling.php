<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Impersonation;

use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Permissions\PermissionTeamContext;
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
 * The Users table asks several times per row, so each verdict and each person's
 * permissions are kept for the request by AccountQuestionMemo, and never here.
 */
final class ImpersonationCeiling
{
    public function permits(Authenticatable $actor, Authenticatable $target): bool
    {
        if (! $actor instanceof Model || ! $target instanceof Model) {
            return false;
        }

        return AccountQuestionMemo::remember('permits', [$actor, $target], [], fn (): bool => $this->sitsAbove($actor, $target));
    }

    /**
     * Whether the actor holds every permission the target holds, account-wide and on each of
     * these sites. Equal permissions are covered. It compares permissions only: whether the
     * actor works on the sites, or is a super admin, is for the caller to decide first.
     *
     * @param  iterable<int>  $siteIds
     */
    public function coversPermissionsOf(Model $actor, Model $target, iterable $siteIds): bool
    {
        // Without site teams every permission lives in the one account-wide context. An
        // embedded install keeps its own assignments, which are always per site.
        if (! InstallMode::isEmbedded() && ! resolve(PermissionRegistrar::class)->teams) {
            $siteIds = [];
        }

        $siteIds = array_values(collect($siteIds)->unique()->sort()->all());

        return AccountQuestionMemo::remember('covers', [$actor, $target], $siteIds, fn (): bool => $this->comparePermissions($actor, $target, $siteIds));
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

        $global = $this->permissionNames($actor, null) ?? [];

        if ($teamId === null || ! resolve(PermissionRegistrar::class)->teams) {
            return $global;
        }

        $held = $this->permissionNames($actor, $teamId);

        return $held === null ? null : $held + $global;
    }

    private function sitsAbove(Model&Authenticatable $actor, Model&Authenticatable $target): bool
    {
        // Only the super admin role held account-wide is above every ceiling: it
        // passes every permission check, so no target can exceed it. This asks
        // for that role itself, not for unrestricted site access, so a later
        // change to what site access calls global cannot open the ceiling.
        if ($this->isSuperAdmin($actor)) {
            return true;
        }

        if (! method_exists($target, 'getAllAssignedSiteIds')) {
            return false;
        }

        $siteIds = array_map(intval(...), resolve(UserAccess::class)->assignedSiteIds($target, acrossAllSites: true)->all());

        if (! SiteUserVisibility::worksOnEverySite($actor, $siteIds)) {
            return false;
        }

        return $this->coversPermissionsOf($actor, $target, $siteIds);
    }

    /** @param  list<int>  $siteIds */
    private function comparePermissions(Model $actor, Model $target, array $siteIds): bool
    {
        // Reading permissions reloads the model's roles, which a table row may still need.
        $target = clone $target;

        $targetGlobal = $this->permissionNames($target, null);

        if ($targetGlobal === null) {
            return false;
        }

        $actorGlobal = $this->permissionNames($actor, null) ?? [];

        if (array_diff_key($targetGlobal, $actorGlobal) !== []) {
            return false;
        }

        foreach ($siteIds as $siteId) {
            $held = $this->permissionNames($target, $siteId);

            // Null marks a super admin role, which bypasses every permission check.
            if ($held === null || array_diff_key($held, ($this->permissionNames($actor, $siteId) ?? []) + $actorGlobal) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Permission names the user holds in one team, directly and through roles,
     * or null when the user holds the super admin role there or cannot be read.
     *
     * @return array<string, true>|null
     */
    private function permissionNames(Model $user, ?int $teamId): ?array
    {
        return AccountQuestionMemo::remember('permissions', [$user], [$teamId], fn (): ?array => $this->readPermissionNames($user, $teamId));
    }

    /** @return array<string, true>|null */
    private function readPermissionNames(Model $user, ?int $teamId): ?array
    {
        return PermissionTeamContext::run($teamId, function () use ($user): ?array {
            $access = resolve(UserAccess::class);

            if (! $user instanceof Authenticatable || ! $access->managesPermissions($user) || ! $access->managesRoles($user)) {
                return null;
            }

            // Loaded here, inside the team, because these models come from a table
            // query and Capell refuses lazy loading. An embedded install reads its own
            // assignments and never the host's roles.
            if (! InstallMode::isEmbedded()) {
                $user->load(['roles.permissions', 'permissions']);
            }

            if ($access->holdsAnyRole($user, $this->superAdminRole())) {
                return null;
            }

            return array_fill_keys($access->permissionNames($user) ?? [], true);
        }, $user);
    }

    private function isSuperAdmin(Model $user): bool
    {
        return AccountQuestionMemo::remember('super admin', [$user], [], fn (): bool => PermissionTeamContext::run(null, function () use ($user): bool {
            $access = resolve(UserAccess::class);

            if (! $user instanceof Authenticatable || ! $access->managesRoles($user)) {
                return false;
            }

            $user->load('roles');

            return $access->holdsAnyRole($user, $this->superAdminRole());
        }, $user));
    }

    private function superAdminRole(): string
    {
        $configured = config('capell.roles.super_admin', config('filament-shield.super_admin.name', 'super_admin'));

        return is_string($configured) && $configured !== '' ? $configured : 'super_admin';
    }
}
