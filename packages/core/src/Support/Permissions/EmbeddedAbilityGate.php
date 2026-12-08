<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The one Gate hook an embedded install adds. It decides only the permission
 * names Capell declares, from Capell's own role assignments, and returns null
 * for every other ability so the host's gates and policies answer as before.
 */
final class EmbeddedAbilityGate
{
    public static function register(Gate $gate): void
    {
        $gate->before(static fn (mixed $user, string $ability): ?bool => resolve(self::class)->answer($user, $ability));
    }

    public function answer(mixed $user, string $ability): ?bool
    {
        if (! InstallMode::isEmbedded() || ! in_array($ability, resolve(RoleTemplatePermissions::class)->declaredPermissions(), true)) {
            return null;
        }

        return $user instanceof Authenticatable
            && resolve(UserAccess::class)->hasPermission($user, $ability);
    }
}
