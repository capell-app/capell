<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Contracts\Auth\Access\Authorizable;

/**
 * Checks a Capell resource permission by name for the signed-in user. A
 * standalone install asks the Gate, as before. An embedded install asks only
 * Capell's role store: resource permission names such as "Update:Theme" can
 * also be the host's own, so the host's gates must not answer them for Capell.
 */
final class CapellAbility
{
    public static function allows(string $permission): bool
    {
        $user = auth()->user();

        if (! InstallMode::isEmbedded()) {
            return $user instanceof Authorizable && $user->can($permission);
        }

        return $user !== null && resolve(UserAccess::class)->hasPermission($user, $permission);
    }
}
