<?php

declare(strict_types=1);

namespace Capell\Admin\Exceptions;

use RuntimeException;

final class FilamentPanelNotRegisteredException extends RuntimeException
{
    public static function forId(string $id): self
    {
        return new self(sprintf('No Filament panel is registered with the id [%s]. Register the panel in a panel provider before resolving it.', $id));
    }

    public static function noCurrentPanel(): self
    {
        return new self('No Filament panel is current. Resolve the panel by id, or set the current panel before resolving it.');
    }
}
