<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Metrics;

use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Removes daily analytics totals older than the retention window: metric rollups with their
 * collection runs, the daily referrer and campaign counts, and the daily page and click counts.
 * Returns the rows removed.
 */
final class PruneMetricDailyRollupsAction
{
    public function __construct(private readonly ActivityMaintenanceUpgrade $upgrade) {}

    /** The first UTC day whose daily totals are kept. Every earlier day is removed. */
    public static function cutoff(?int $days = null): CarbonImmutable
    {
        $days = max(30, min(3650, $days ?? (int) config('capell.analytics.daily_rollup_retention_days', 365)));

        return CarbonImmutable::now('UTC')->subDays($days)->startOfDay();
    }

    public function execute(?int $days = null, bool $pretend = false): int
    {
        $cutoff = self::cutoff($days);
        $rollups = MetricDailyRollup::query()->where('day', '<', $cutoff);
        $sources = ActivitySourceDay::query()->where('day', '<', $cutoff->toDateString());
        $subjects = ActivitySubjectDay::query()->where('day', '<', $cutoff->toDateString());

        if ($pretend) {
            return $rollups->count() + $sources->count() + $subjects->count();
        }

        // The runs removed here are what shows the activity prunes that a day was counted, so none
        // goes while the activity held from before this release is still to be counted again.
        $refusal = $this->upgrade->pruneRefusal('Daily analytics totals');

        throw_if($refusal !== null, RuntimeException::class, $refusal);

        ActivityMaintenanceLock::assertStillHeld();

        $count = $rollups->delete() + $sources->delete() + $subjects->delete();
        MetricCollectionRun::query()->where('day', '<', $cutoff)->delete();

        return $count;
    }
}
