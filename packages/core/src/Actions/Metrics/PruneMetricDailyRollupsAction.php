<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Metrics;

use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Carbon\CarbonImmutable;

/**
 * Removes daily analytics totals older than the retention window: metric rollups with their
 * collection runs, the daily referrer and campaign counts, and the daily page and click counts.
 * Returns the rows removed.
 */
final class PruneMetricDailyRollupsAction
{
    public function execute(?int $days = null, bool $pretend = false): int
    {
        $days = max(30, min(3650, $days ?? (int) config('capell.analytics.daily_rollup_retention_days', 365)));
        $cutoff = CarbonImmutable::now('UTC')->subDays($days)->startOfDay();
        $rollups = MetricDailyRollup::query()->where('day', '<', $cutoff);
        $sources = ActivitySourceDay::query()->where('day', '<', $cutoff->toDateString());
        $subjects = ActivitySubjectDay::query()->where('day', '<', $cutoff->toDateString());

        if ($pretend) {
            return $rollups->count() + $sources->count() + $subjects->count();
        }

        $count = $rollups->delete() + $sources->delete() + $subjects->delete();
        MetricCollectionRun::query()->where('day', '<', $cutoff)->delete();

        return $count;
    }
}
