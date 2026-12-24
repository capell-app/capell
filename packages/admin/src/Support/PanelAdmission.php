<?php

declare(strict_types=1);

namespace Capell\Admin\Support;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;

/**
 * Whether a person may open a panel, by the rule Filament's own sign-in check uses: the User model decides
 * in canAccessPanel(), and a model that does not implement FilamentUser is let in on a local machine only.
 * Capell is added to applications whose User model it never changes, so it cannot expect the method.
 */
final class PanelAdmission
{
    public static function admits(?object $person, Panel $panel): bool
    {
        if ($person === null) {
            return false;
        }

        return $person instanceof FilamentUser
            ? $person->canAccessPanel($panel)
            : config('app.env') === 'local';
    }
}
