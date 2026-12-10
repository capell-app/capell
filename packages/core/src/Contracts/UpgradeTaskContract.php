<?php

declare(strict_types=1);

namespace Capell\Core\Contracts;

use Capell\Core\Data\UpgradeContext;

/**
 * Work that `capell:upgrade` repeats on every complete upgrade, such as refreshing generated
 * permissions or caches. Tag implementations `capell.upgrade-tasks`. For a change that must be
 * applied once, use an UpgradeStepContract instead.
 */
interface UpgradeTaskContract
{
    /**
     * Short human-readable name shown in the upgrade output.
     */
    public function label(): string;

    /**
     * Run the task after migrations and upgrade steps. Return true on success; return false or
     * throw to fail the upgrade, with the exception message reported to the person running it.
     */
    public function run(UpgradeContext $context): bool;
}
