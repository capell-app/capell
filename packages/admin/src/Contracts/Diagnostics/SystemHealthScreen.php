<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Diagnostics;

/**
 * Marks the panel page that shows how the system is doing. A message about a fault links to it for the
 * people its own canAccess() lets in.
 */
interface SystemHealthScreen
{
    public static function canAccess(): bool;

    /** @param  array<mixed>  $parameters */
    public static function getUrl(array $parameters = []): string;
}
