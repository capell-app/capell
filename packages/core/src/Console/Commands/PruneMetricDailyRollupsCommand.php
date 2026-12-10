<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Metrics\PruneMetricDailyRollupsAction;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Illuminate\Console\Command;
use Throwable;

final class PruneMetricDailyRollupsCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'capell:metrics:prune {--days= : Retention window in days} {--pretend : Report rows without deleting them}';

    protected $description = 'Prune expired daily metric rollups, their provenance runs and daily source counts.';

    public function handle(PruneMetricDailyRollupsAction $action, ActivityMaintenanceLock $lock): int
    {
        try {
            // The activity rollup takes the same lock, so nothing is removed while a day is being counted.
            return $lock->run(function () use ($action): int {
                $days = $this->option('days');
                $days = is_string($days) && $days !== '' ? (int) $days : null;

                $count = $action->execute($days, (bool) $this->option('pretend'));
                $this->info(sprintf('%s %d daily metric rollup and source row(s).', $this->option('pretend') ? 'Would prune' : 'Pruned', $count));

                return self::SUCCESS;
            });
        } catch (Throwable $throwable) {
            $this->error($throwable->getMessage());

            return self::FAILURE;
        }
    }
}
