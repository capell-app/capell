<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Contracts\Permissions\UserAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * "Show developer tools" is a switch on a person's account, not a role. It shows the
 * developer tools in the sidebar and the site checks on the dashboard. The super admin
 * always sees them, and only the super admin may switch them on or off for someone.
 */
final class DeveloperTools
{
    public const string COLUMN = 'show_developer_tools';

    public static function shownTo(?Authenticatable $user): bool
    {
        if (! $user instanceof Model) {
            return false;
        }

        if (self::switchedOnFor($user)) {
            return true;
        }

        return resolve(UserAccess::class)->isGlobalAdministrator($user);
    }

    /** Only the switch itself: true when it is on for this person, whatever their roles. */
    public static function switchedOnFor(?Authenticatable $user): bool
    {
        // A user loaded without the column, or a host table without it, has the switch off.
        return $user instanceof Model
            && array_key_exists(self::COLUMN, $user->getAttributes())
            && filter_var($user->getAttributes()[self::COLUMN], FILTER_VALIDATE_BOOL);
    }

    public static function mayChange(?Authenticatable $actor): bool
    {
        return $actor instanceof Model && resolve(UserAccess::class)->isGlobalAdministrator($actor);
    }
}
