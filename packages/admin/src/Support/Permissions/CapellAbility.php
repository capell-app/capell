<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;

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
        if (! InstallMode::isEmbedded()) {
            return $user instanceof Authorizable && $user->can($permission);
        }

        return $user instanceof Authenticatable && resolve(UserAccess::class)->hasPermission($user, $permission);
    }
}
