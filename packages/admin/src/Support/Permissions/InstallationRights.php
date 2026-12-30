<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Admin\Enums\CapellPermission;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\AccessReadMemo;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Extensions and upgrades belong to the whole installation and to no site. The right to manage them
 * counts only for somebody who looks after every site: a super admin, or somebody who works on all
 * sites there are and holds the right on each of them.
 */
final class InstallationRights
{
    /** @return list<string> */
    public static function names(): array
    {
        return [
            CapellPermission::ManageExtensions->name(),
            CapellPermission::RunUpgrades->name(),
        ];
    }

    public static function includes(string $permission): bool
    {
        return in_array($permission, self::names(), true);
    }

    public static function countFor(mixed $user, string $permission): bool
    {
        if (! $user instanceof Authenticatable) {
            return false;
        }

        $tables = [(new Site)->getTable(), (new RoleAssignment)->getTable()];

        if ($user instanceof Model) {
            $tables[] = $user->getTable();
        }

        // A table of extensions asks once per row and button, also after a press on one of them has written something.
        return resolve(AccessReadMemo::class)->remember(
            self::class . serialize([$user::class, $user->getAuthIdentifier(), $permission]),
            $tables,
            static function () use ($user, $permission): bool {
                $access = SiteAccess::forActor($user, acrossAssignedSites: true);

                if ($access->isGlobal()) {
                    return true;
                }

                $everySite = Site::query()->get(['id']);

                return $everySite->every(
                    static fn (Site $site): bool => $access->can($site) && CapellAbility::allowsOnSite($user, $permission, $site),
                );
            },
        );
    }
}
