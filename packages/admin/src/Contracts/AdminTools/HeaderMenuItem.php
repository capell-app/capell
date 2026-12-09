<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\AdminTools;

/**
 * An entry a package adds to the admin header's Tools menu, shown to every admin user who can see it.
 * Tag the implementation with HeaderMenuItem::TAG. The admin settings page lists each one by label,
 * and a site can switch it off; key() is stored in AdminSettings::$header_items, so keep it stable.
 *
 * @experimental
 */
interface HeaderMenuItem
{
    public const string TAG = 'capell-admin:header-menu-items';

    /** Stable snake_case key, such as "ask_ai". */
    public function key(): string;

    /** Label for the admin settings toggle. */
    public function label(): string;

    /** Markup for the Tools menu row; an empty string shows nothing (for example when the user may not use it). */
    public function render(): string;
}
