<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Activity;

use Capell\Core\Data\Activity\ActivityRangeData;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Activity\ActivityClickSubject;
use Capell\Core\Support\Metrics\ActivityVisitorsDailyMetricsCollector;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Reads what Core's counter recorded for some sites over a range of whole UTC days: page views,
 * clicks, the top and trending pages, the top clicks, where visits came from, and visitor-days.
 * This is the one reader for those figures, so the dashboard and any package that reports them
 * show the same numbers.
 *
 * A day whose page and click counts are rolled up is read from {@see ActivitySubjectDay}, and
 * any other day, such as today, from the raw buckets, so no day is counted twice. The caller
 * decides which sites the reader may see and passes only those.
 */
final class ReadActivityRangeAction
{
    /**
     * @param  list<int>  $siteIds
     */
    public function execute(array $siteIds, ?string $language, CarbonImmutable $firstDay, CarbonImmutable $lastDay, int $limit): ActivityRangeData
    {
        $firstDay = $firstDay->utc()->startOfDay();
        $lastDay = $lastDay->utc()->startOfDay();

        throw_if($lastDay->lessThan($firstDay), InvalidArgumentException::class, 'The activity range must end on or after its first day.');
        throw_if($limit < 1, InvalidArgumentException::class, 'The activity range limit must be at least 1.');

        $days = (int) $firstDay->diffInDays($lastDay) + 1;
        $pages = $this->subjectCounts($siteIds, $language, ActivityBucketSubjectEnum::PageView, $firstDay, $lastDay);
        $clicks = $this->subjectCounts($siteIds, $language, ActivityBucketSubjectEnum::Click, $firstDay, $lastDay);
        $previousPages = $this->subjectCounts($siteIds, $language, ActivityBucketSubjectEnum::PageView, $firstDay->subDays($days), $firstDay->subDay());
        $visitorDays = $this->visitorDays($siteIds, $language, $firstDay, $lastDay);

        return new ActivityRangeData(
            firstDay: $firstDay->toDateString(),
            lastDay: $lastDay->toDateString(),
            days: $days,
            pageViews: array_sum($pages),
            clicks: array_sum($clicks),
            visitorDays: $visitorDays,
            averageDailyVisitors: round($visitorDays / $days, 1),
            topPages: $this->topPages($pages, $limit),
            trendingPages: $this->trendingPages($pages, $previousPages, $limit),
            topClicks: $this->topClicks($clicks, $limit),
            topSources: $this->topSources($siteIds, $language, $firstDay, $lastDay, $limit),
        );
    }

    /** A page-view key is the page URL's id. The overflow row, or anything else, is not a page. */
    private static function pageUrlId(string $key): ?int
    {
        return preg_match('/\A[1-9]\d{0,18}\z/', $key) === 1 ? (int) $key : null;
    }

    /**
     * Each page's or click name's count over the days, busiest first.
     *
     * @param  list<int>  $siteIds
     * @return array<string, int>
     */
    private function subjectCounts(array $siteIds, ?string $language, ActivityBucketSubjectEnum $type, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $rolledUp = $this->completedDays(RollupActivitySubjectDaysAction::OWNER_PACKAGE, RollupActivitySubjectDaysAction::COLLECTOR_KEY, $firstDay, $lastDay);
        $counts = [];

        if ($rolledUp !== []) {
            $rows = ActivitySubjectDay::query()
                ->whereIn('site_id', $siteIds)
                ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
                ->where('subject_type', $type->value)
                ->whereIn('day', $rolledUp)
                ->select('subject_key')
                ->selectRaw('SUM(count) AS total_count')
                ->groupBy('subject_key')
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $counts[(string) data_get($row, 'subject_key')] = (int) data_get($row, 'total_count');
            }
        }

        foreach ($this->rawIntervals($firstDay, $lastDay, $rolledUp) as [$start, $end]) {
            $rows = ActivityBucket::query()
                ->whereIn('site_id', $siteIds)
                ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
                ->where('subject_type', $type->value)
                ->where('bucket_started_at', '>=', $start)
                ->where('bucket_started_at', '<', $end)
                ->select('subject_key')
                ->selectRaw('SUM(count) AS total_count')
                ->groupBy('subject_key')
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $key = (string) data_get($row, 'subject_key');
                $counts[$key] = ($counts[$key] ?? 0) + (int) data_get($row, 'total_count');
            }
        }

        uksort($counts, static fn (string|int $a, string|int $b): int => [$counts[$b], (string) $a] <=> [$counts[$a], (string) $b]);

        return array_combine(array_map(strval(...), array_keys($counts)), array_values($counts));
    }

    /**
     * The runs of consecutive days that are not rolled up, as [start, end) instants.
     *
     * @param  list<string>  $rolledUp
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function rawIntervals(CarbonImmutable $firstDay, CarbonImmutable $lastDay, array $rolledUp): array
    {
        $rolled = array_flip($rolledUp);
        $intervals = [];
        $open = null;

        for ($day = $firstDay; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()) {
            if (isset($rolled[$day->toDateString()])) {
                if ($open instanceof CarbonImmutable) {
                    $intervals[] = [$open, $day];
                    $open = null;
                }

                continue;
            }

            $open ??= $day;
        }

        if ($open instanceof CarbonImmutable) {
            $intervals[] = [$open, $lastDay->addDay()];
        }

        return $intervals;
    }

    /** @return list<string> */
    private function completedDays(string $ownerPackage, string $collectorKey, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        return array_values(array_unique(MetricCollectionRun::query()
            ->where('owner_package', $ownerPackage)
            ->where('collector_key', $collectorKey)
            ->where('status', MetricCollectionRunStatus::Completed)
            ->whereDate('day', '>=', $firstDay->toDateString())
            ->whereDate('day', '<=', $lastDay->toDateString())
            ->pluck('day')
            ->map(static fn (mixed $day): string => $day instanceof DateTimeInterface ? $day->format('Y-m-d') : substr((string) $day, 0, 10))
            ->all()));
    }

    /**
     * Each day's distinct visitors, added up: from the daily rollup once a day is rolled up,
     * and from the day's markers before that.
     *
     * @param  list<int>  $siteIds
     */
    private function visitorDays(array $siteIds, ?string $language, CarbonImmutable $firstDay, CarbonImmutable $lastDay): int
    {
        $rolledUp = $this->completedDays(ActivityVisitorsDailyMetricsCollector::OWNER_PACKAGE, ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY, $firstDay, $lastDay);
        $total = 0;

        if ($rolledUp !== []) {
            $total += (int) MetricDailyRollup::query()
                ->where('owner_package', ActivityVisitorsDailyMetricsCollector::OWNER_PACKAGE)
                ->where('collector_key', ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY)
                ->where('metric_key', ActivityVisitorsDailyMetricsCollector::UNIQUE_VISITORS_METRIC)
                ->whereIn('site_id', $siteIds)
                ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
                ->whereDate('day', '>=', $firstDay->toDateString())
                ->whereDate('day', '<=', $lastDay->toDateString())
                ->get(['day', 'value'])
                ->filter(static fn (MetricDailyRollup $rollup): bool => in_array($rollup->day->format('Y-m-d'), $rolledUp, true))
                ->sum(static fn (MetricDailyRollup $rollup): int => (int) $rollup->value);
        }

        // A marker is unique per site, language and day, so its rows are already visitor-days.
        foreach ($this->rawIntervals($firstDay, $lastDay, $rolledUp) as [$start, $end]) {
            $total += ActivityVisitor::query()
                ->whereIn('site_id', $siteIds)
                ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
                ->where('day', '>=', $start->toDateString())
                ->where('day', '<', $end->toDateString())
                ->count();
        }

        return $total;
    }

    /**
     * @param  array<string, int>  $pages
     * @return list<array{pageUrlId: int, count: int}>
     */
    private function topPages(array $pages, int $limit): array
    {
        $top = [];

        foreach ($this->withExistingPages($pages, static fn (string $key): ?int => self::pageUrlId($key)) as $key => $count) {
            $top[] = ['pageUrlId' => (int) self::pageUrlId((string) $key), 'count' => $count];

            if (count($top) === $limit) {
                break;
            }
        }

        return $top;
    }

    /**
     * Pages viewed more in the range than in the equal range before it, those that gained most
     * first. A page needs at least two views in the range to trend.
     *
     * @param  array<string, int>  $pages
     * @param  array<string, int>  $previousPages
     * @return list<array{pageUrlId: int, count: int, change: int}>
     */
    private function trendingPages(array $pages, array $previousPages, int $limit): array
    {
        if ($previousPages === []) {
            return [];
        }

        $changes = [];

        foreach ($pages as $key => $count) {
            $change = $count - ($previousPages[$key] ?? 0);

            if ($count >= 2 && $change > 0 && self::pageUrlId((string) $key) !== null) {
                $changes[(string) $key] = $change;
            }
        }

        uksort($changes, static fn (string|int $a, string|int $b): int => [$changes[$b], (string) $a] <=> [$changes[$a], (string) $b]);
        $trending = [];

        foreach ($this->withExistingPages($changes, static fn (string $key): ?int => self::pageUrlId($key)) as $key => $change) {
            $trending[] = ['pageUrlId' => (int) self::pageUrlId((string) $key), 'count' => $pages[(string) $key], 'change' => $change];

            if (count($trending) === $limit) {
                break;
            }
        }

        return $trending;
    }

    /**
     * @param  array<string, int>  $clicks
     * @return list<array{pageUrlId: int, name: string, count: int}>
     */
    private function topClicks(array $clicks, int $limit): array
    {
        $top = [];
        $pageOf = static fn (string $key): ?int => ActivityClickSubject::parse($key)['pageUrlId'] ?? null;

        foreach ($this->withExistingPages($clicks, $pageOf) as $key => $count) {
            $subject = ActivityClickSubject::parse((string) $key);

            if ($subject === null) {
                continue;
            }

            $top[] = ['pageUrlId' => $subject['pageUrlId'], 'name' => $subject['name'], 'count' => $count];

            if (count($top) === $limit) {
                break;
            }
        }

        return $top;
    }

    /**
     * The entries whose page still exists, in order. The overflow row and any key that names no
     * page are left out.
     *
     * @param  array<string, int>  $entries
     * @param  callable(string): ?int  $pageOf
     * @return array<string, int>
     */
    private function withExistingPages(array $entries, callable $pageOf): array
    {
        $pageIds = [];

        foreach (array_keys($entries) as $key) {
            $pageId = $pageOf((string) $key);

            if ($pageId !== null) {
                $pageIds[(string) $key] = $pageId;
            }
        }

        $existing = [];

        foreach (array_chunk(array_values(array_unique($pageIds)), 500) as $chunk) {
            foreach (PageUrl::query()->whereIn('id', $chunk)->pluck('id') as $id) {
                $existing[(int) $id] = true;
            }
        }

        return array_filter(
            $entries,
            static fn (string|int $key): bool => isset($pageIds[(string) $key]) && isset($existing[$pageIds[(string) $key]]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<array{type: string, name: string, count: int}>
     */
    private function topSources(array $siteIds, ?string $language, CarbonImmutable $firstDay, CarbonImmutable $lastDay, int $limit): array
    {
        $rows = ActivitySourceDay::query()
            ->whereIn('site_id', $siteIds)
            // Plain comparisons on the date column, so the database can use its day index.
            ->where('day', '>=', $firstDay->toDateString())
            ->where('day', '<=', $lastDay->toDateString())
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
            ->select(['source_type', 'source_key'])
            ->selectRaw('SUM(count) AS total_count')
            ->groupBy('source_type', 'source_key')
            ->orderByDesc('total_count')
            ->orderBy('source_type')
            ->orderBy('source_key')
            ->limit($limit)
            ->toBase()
            ->get();
        $sources = [];

        foreach ($rows as $row) {
            $type = ActivitySourceTypeEnum::tryFrom((string) data_get($row, 'source_type'));

            if (! $type instanceof ActivitySourceTypeEnum) {
                continue;
            }

            $sources[] = [
                'type' => $type->value,
                'name' => (string) data_get($row, 'source_key'),
                'count' => (int) data_get($row, 'total_count'),
            ];
        }

        return $sources;
    }
}
