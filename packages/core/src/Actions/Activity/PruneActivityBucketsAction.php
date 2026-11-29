<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Models\ActivityBucket;
use Capell\Core\Support\Activity\ActivityRawRetention;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PruneActivityBucketsAction
{
    public function __construct(private readonly ActivityRawRetention $retention) {}

    public function execute(?int $days = null, bool $pretend = false): int
    {
        // Whole UTC days go, so a day is either held whole or gone, and the rollups can tell which.
        $cutoff = $this->retention->bucketCutoff($days);
        $query = ActivityBucket::query()->where('bucket_started_at', '<', $cutoff);

        if ($pretend) {
            return $query->count();
        }

        $daysWithRows = (clone $query)
            ->select(DB::raw('DATE(bucket_started_at) AS activity_day'))
            ->distinct()
            ->pluck('activity_day')
            ->map($this->normalizeDay(...))
            ->values()
            ->all();

        // A day's buckets go only once both its daily totals and its page and click counts are
        // rolled up from the whole day, so nothing is lost that a report still needs.
        $counted = array_intersect(
            $this->retention->wholeDaysCounted(ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE, ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, $daysWithRows),
            $this->retention->wholeDaysCounted(RollupActivitySubjectDaysAction::OWNER_PACKAGE, RollupActivitySubjectDaysAction::COLLECTOR_KEY, $daysWithRows),
        );

        throw_if(array_diff($daysWithRows, $counted) !== [], RuntimeException::class, 'Activity buckets were not pruned because one or more expired days have not been rolled up since the day ended. Run capell:activity:rollup, which rolls up every held day still missing one.');

        return $query->delete();
    }

    private function normalizeDay(mixed $day): string
    {
        return $day instanceof DateTimeInterface
            ? $day->format('Y-m-d')
            : substr((string) $day, 0, 10);
    }
}
