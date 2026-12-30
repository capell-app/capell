<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use Exception;

/** Nothing was changed, and the message tells the person what to do first. */
final class PackageUninstallRefusedException extends Exception implements TellsPeopleWhy
{
    /** @param list<string> $dependents */
    public static function neededBy(string $package, array $dependents): self
    {
        return new self(__('capell-core::extensions.uninstall_needed_by', [
            'package' => $package,
            'dependents' => implode(', ', $dependents),
        ]));
    }

    public function whyForPeople(): string
    {
        return $this->getMessage();
    }
}
