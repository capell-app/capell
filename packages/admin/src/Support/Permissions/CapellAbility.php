<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

/**
 * Checks a Capell resource or page permission by name. A
 * standalone install asks the Gate, as before. An embedded install asks only
 * Capell's role store: resource permission names such as "Update:Theme" can
 * also be the host's own, so the host's gates must not answer them for Capell.
 */
final class CapellAbility
{
    public static function allows(string $permission): bool
    {
        return self::allowsFor(auth()->user(), $permission);
    }

    public static function allowsFor(mixed $user, string $permission): bool
    {
        return self::holds($user, $permission)
            && (! InstallationRights::includes($permission) || InstallationRights::countFor($user, $permission));
    }

    /** Whether the person holds the permission on this site, whichever site they are working on. */
    public static function allowsOnSite(mixed $user, string $permission, Site $site): bool
    {
        if (! $user instanceof Authenticatable) {
            return false;
        }

        $access = resolve(UserAccess::class);

        if (! InstallMode::isEmbedded()) {
            // An account that cannot be given a role on one site holds nothing on any.
            if (! method_exists($user, 'hasPermissionForSite')) {
                return false;
            }

            if (! resolve(PermissionRegistrar::class)->teams && ! $access->isGlobalAdministrator($user)) {
                $siteIds = $access->assignedSiteIds($user, acrossAllSites: true);

                // Without a role record for each site, somebody who works on certain sites has their rights on those only.
                if ($siteIds->isNotEmpty() && $siteIds->doesntContain($site->getKey())) {
                    return false;
                }
            }
        }

        return PermissionTeamContext::run(
            $site->getKey(),
            static fn (): bool => $access->hasPermission($user, $permission),
            $user instanceof Model ? $user : null,
        );
    }

    /** Whether the person holds the permission where they work, also one that counts only on every site. */
    public static function holds(mixed $user, string $permission): bool
    {
        if (! InstallMode::isEmbedded()) {
            return match (true) {
                is_object($user) && method_exists($user, 'can') => $user->can($permission) === true,
                default => $user instanceof Authenticatable && Gate::forUser($user)->allows($permission),
            };
        }

        return $user instanceof Authenticatable && resolve(UserAccess::class)->hasPermission($user, $permission);
    }
}
