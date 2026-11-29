<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PruneActivityBucketsAction
{
    public function __construct(private readonly ActivitySettingsReader $settings) {}

    public function execute(?int $days = null, bool $pretend = false): int
    {
        $days = max(1, min(7, $days ?? $this->settings->retentionDays()));
        $cutoff = CarbonImmutable::now('UTC')->subDays($days);
        $query = ActivityBucket::query()->where('bucket_started_at', '<', $cutoff);

        if ($pretend) {
            return $query->count();
        }

        $daysWithRows = $query
            ->select(DB::raw('DATE(bucket_started_at) AS activity_day'))
            ->distinct()
            ->pluck('activity_day')
            ->map($this->normalizeDay(...))
            ->values()
            ->all();

        if ($daysWithRows !== []) {
            // A day's buckets go only once both its daily totals and its page and click counts
            // are rolled up, so nothing is lost that a report still needs.
            $completedDays = array_values(array_filter(
                $daysWithRows,
                fn (string $day): bool => $this->rolledUp($day, ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE, ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY)
                    && $this->rolledUp($day, RollupActivitySubjectDaysAction::OWNER_PACKAGE, RollupActivitySubjectDaysAction::COLLECTOR_KEY),
            ));

            throw_if(array_diff($daysWithRows, $completedDays) !== [], RuntimeException::class, 'Activity buckets were not pruned because one or more expired days lack a completed daily rollup. Run capell:activity:rollup, which rolls up every held day still missing one.');
        }

        return $query->delete();
    }

    private function rolledUp(string $day, string $ownerPackage, string $collectorKey): bool
    {
        return MetricCollectionRun::query()
            ->where('owner_package', $ownerPackage)
            ->where('collector_key', $collectorKey)
            ->where('status', MetricCollectionRunStatus::Completed)
            ->whereDate('day', $day)
            ->exists();
    }

    private function normalizeDay(mixed $day): string
    {
        return $day instanceof DateTimeInterface
            ? $day->format('Y-m-d')
            : substr((string) $day, 0, 10);
    }
}
