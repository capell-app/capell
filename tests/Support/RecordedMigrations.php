<?php

declare(strict_types=1);

namespace Capell\Tests\Support;

use Capell\Core\Actions\Diagnostics\ResolvePendingMigrationsAction;
use Capell\Core\Actions\Upgrade\ResolvePendingSettingsMigrationsAction;
use Capell\Core\Actions\Upgrade\ResolvePendingUpgradeMigrationsAction;
use Illuminate\Database\Migrations\Migrator;

final class RecordedMigrations
{
    /**
     * The Testbench harness has migrations that it never runs or records. A healthy install has none waiting, neither
     * for a migrate nor for the upgrade.
     */
    public static function asOnAHealthyInstall(): void
    {
        $repository = resolve(Migrator::class)->getRepository();
        $upgrade = ResolvePendingUpgradeMigrationsAction::run();
        $waiting = [
            ...ResolvePendingMigrationsAction::run(),
            ...array_keys([...$upgrade->core, ...$upgrade->published, ...ResolvePendingSettingsMigrationsAction::run($repository->getRan())]),
        ];

        foreach (array_unique($waiting) as $migration) {
            $repository->log($migration, $repository->getNextBatchNumber());
        }
    }
}
