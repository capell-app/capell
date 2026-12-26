<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\UpdateEverything;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Support\Permissions\CapellAbility;
use Illuminate\Support\Facades\Auth;

/** Who may update a site: whoever may run upgrades, asked on the page, on every click and again by the worker. */
final class UpdateEverythingRight
{
    public static function has(mixed $user): bool
    {
        return $user !== null && CapellAbility::allowsFor($user, CapellPermission::RunUpgrades->name());
    }

    public static function assert(mixed $user): void
    {
        abort_unless(self::has($user), 403);
    }

    /** The account as it is now, not as it was when the person clicked. */
    public static function stillHeldBy(int|string $userId): bool
    {
        return self::has(Auth::guard()->getProvider()?->retrieveById($userId));
    }
}
