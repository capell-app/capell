<?php

declare(strict_types=1);

namespace Capell\Core\Events;

use Capell\Core\Data\PackageData;

final readonly class InstalledRuntimeRefreshed
{
    /** @param  bool  $applicationStarting  True when the package was on already and starts with the application, as in every request and command. */
    public function __construct(public PackageData $package, public bool $applicationStarting = false) {}
}
