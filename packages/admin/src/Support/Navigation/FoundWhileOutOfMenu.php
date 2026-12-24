<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

/**
 * A screen that leaves the menu while it is empty, but that the admin search still finds.
 *
 * @internal
 */
interface FoundWhileOutOfMenu
{
    /** Whether the menu would list the screen once it has something to show. */
    public static function belongsInMenu(): bool;
}
