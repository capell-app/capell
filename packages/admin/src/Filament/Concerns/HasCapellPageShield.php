<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Capell\Admin\Policies\Concerns\ResolvesShieldPermission;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Enums\Install\InstallMode;

/**
 * Shield's page access, except in an embedded install. There a Capell page's
 * permission name (for example "View:SettingsPage") can also be the host's own,
 * so only Capell's role store decides who may open it.
 */
trait HasCapellPageShield
{
    use HasPageShield {
        HasPageShield::canAccess as shieldCanAccess;
    }
    use ResolvesShieldPermission;

    public static function canAccess(): bool
    {
        if (! InstallMode::isEmbedded()) {
            return static::shieldCanAccess();
        }

        return CapellAbility::allows(self::permission('view', class_basename(static::class)));
    }
}
