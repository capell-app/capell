<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Filament;

use Capell\Admin\Exceptions\FilamentPanelNotRegisteredException;
use Filament\Facades\Filament;
use Filament\Panel;

/**
 * Resolves Filament panels where the caller needs one to exist.
 *
 * Filament returns null for an unknown panel id and when no panel is current.
 * Callers that cannot continue without a panel use these methods, so a missing
 * panel fails with a clear exception instead of a null passed further down.
 */
final class FilamentPanels
{
    public static function get(string $id, bool $isStrict = true): Panel
    {
        return Filament::getPanel($id, $isStrict) ?? throw FilamentPanelNotRegisteredException::forId($id);
    }

    public static function current(): Panel
    {
        return Filament::getCurrentPanel() ?? throw FilamentPanelNotRegisteredException::noCurrentPanel();
    }
}
