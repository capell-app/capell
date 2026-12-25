<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Exception;

/** Nothing was changed, and the message tells the person what to do first. */
final class PackageUninstallRefusedException extends Exception
{
    /** @param list<string> $dependents */
    public static function neededBy(string $package, array $dependents): self
    {
        return new self(__('capell-core::extensions.uninstall_needed_by', [
            'package' => $package,
            'dependents' => implode(', ', $dependents),
        ]));
    }
}
