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
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Capell\Core\Support\Activity\ActivityNotFoundCounts;
use Capell\Core\Support\Activity\ActivityRawRetention;
use Capell\Core\Support\Activity\ActivitySource;
use Capell\Core\Support\Metrics\ActivityVisitorsDailyMetricsCollector;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Reads what Core's counter recorded for some sites over a range of whole UTC days: page views,
 * clicks, the top and trending pages, the top clicks, where visits came from, visitor-days, and
 * the paths answered with the not-found page.
 * This is the one reader for those figures, so the dashboard and any package that reports them
 * show the same numbers.
 *
 * A day whose page and click counts are rolled up is read from {@see ActivitySubjectDay}, and
 * any other day, such as today, from the raw buckets, so no day is counted twice. The caller
 * decides which sites the reader may see and passes only those.
 */
final readonly class ReadActivityRangeAction
{
    public function __construct(
        private ActivityRawRetention $retention,
        private ActivityMaintenanceUpgrade $upgrade,
    ) {}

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
        ['counts' => $pages, 'scopes' => $pageScopes] = $this->scopedSubjectCounts($siteIds, $language, ActivityBucketSubjectEnum::PageView, $firstDay, $lastDay);
        $clicks = $this->subjectCounts($siteIds, $language, ActivityBucketSubjectEnum::Click, $firstDay, $lastDay);
        // Trending needs both periods counted in full. Compared with a period whose older days
        // are lost, every page would look as if it had gained. A previous period counted in full
        // with no views is known, so a page that gained from nothing trends.
        $previousPages = $this->isWhollyCounted($firstDay, $lastDay) && $this->isWhollyCounted($firstDay->subDays($days), $firstDay->subDay())
            ? $this->subjectCounts($siteIds, $language, ActivityBucketSubjectEnum::PageView, $firstDay->subDays($days), $firstDay->subDay())
            : null;
        $uncountedBefore = $previousPages === null
            ? []
            : $this->uncountedPageViews($siteIds, $language, $firstDay->subDays($days), $firstDay->subDay(), $pageScopes);
        $visitorDays = $this->visitorDays($siteIds, $language, $firstDay, $lastDay);
        $notFound = $this->subjectCounts($siteIds, $language, ActivityBucketSubjectEnum::NotFound, $firstDay, $lastDay);

        return new ActivityRangeData(
            firstDay: $firstDay->toDateString(),
            lastDay: $lastDay->toDateString(),
            days: $days,
            pageViews: array_sum($pages),
            clicks: array_sum($clicks),
            visitorDays: $visitorDays,
            averageDailyVisitors: round($visitorDays / $days, 1),
            topPages: $this->topPages($pages, $limit),
            trendingPages: $this->trendingPages($pages, $previousPages, $uncountedBefore, $limit),
            topClicks: $this->topClicks($clicks, $limit),
            topSources: $this->topSources($siteIds, $language, $firstDay, $lastDay, $limit),
            notFound: array_sum($notFound),
            topNotFoundPaths: $this->topNotFound($notFound, $limit),
        );
    }

    /**
     * The requested paths the sites answered with their not-found page over the days, most
     * requested first, and the total. Paths kept back for privacy or over the cardinality cap
     * count under {@see ActivitySource::OTHER}, which is left out of the list but kept in the
     * total.
     *
     * @param  list<int>  $siteIds
     * @return array{total: int, paths: list<array{path: string, count: int}>}
     */
    public function notFoundPaths(array $siteIds, ?string $language, CarbonImmutable $firstDay, CarbonImmutable $lastDay, int $limit): array
    {
        $firstDay = $firstDay->utc()->startOfDay();
        $lastDay = $lastDay->utc()->startOfDay();

        throw_if($lastDay->lessThan($firstDay), InvalidArgumentException::class, 'The activity range must end on or after its first day.');
        throw_if($limit < 1, InvalidArgumentException::class, 'The activity range limit must be at least 1.');

        $counts = $this->subjectCounts($siteIds, $language, ActivityBucketSubjectEnum::NotFound, $firstDay, $lastDay);

        return ['total' => array_sum($counts), 'paths' => $this->topNotFound($counts, $limit)];
    }

    /**
     * Each day's distinct visitors, added up.
     *
     * A day whose markers are all still held is counted from them. A site-wide figure counts
     * each marker once per site and day, so a visitor who read two languages is one visitor
     * that day. An older day comes from its daily rollup: the site figure, or the language's
     * when a language is asked for. A day rolled up before the site figure existed falls back
     * to adding its languages.
     *
     * @param  list<int>  $siteIds
     */
    public function visitorDays(array $siteIds, ?string $language, CarbonImmutable $firstDay, CarbonImmutable $lastDay): int
    {
        $firstDay = $firstDay->utc()->startOfDay();
        $lastDay = $lastDay->utc()->startOfDay();

        if ($lastDay->lessThan($firstDay)) {
            return 0;
        }

        $heldFrom = $this->visitorsHeldFrom($lastDay);
        $total = 0;

        if ($firstDay->lessThan($heldFrom)) {
            $total += $this->rolledUpVisitorDays($siteIds, $language, $firstDay, $heldFrom->subDay()->min($lastDay));
        }

        if ($heldFrom->lessThanOrEqualTo($lastDay)) {
            $markers = ActivityVisitor::query()
                ->whereIn('site_id', $siteIds)
                ->where('day', '>=', $firstDay->max($heldFrom)->toDateString())
                // The day column can hold a time on some databases, so the end is the next day.
                ->where('day', '<', $lastDay->addDay()->toDateString());

            // A marker is unique per site, language and day, so with a language its rows are
            // already visitor-days.
            $total += $language !== null
                ? (clone $markers)->where('language', $language)->count()
                : (int) (clone $markers)
                    ->toBase()
                    ->select(['site_id', 'day'])
                    ->selectRaw('COUNT(DISTINCT visitor_hash) AS visitors')
                    ->groupBy('site_id', 'day')
                    ->get()
                    ->sum(static fn (object $row): int => (int) data_get($row, 'visitors'));
        }

        return $total;
    }

    /** A page-view key is the page URL's id. The overflow row, or anything else, is not a page. */
    private static function pageUrlId(string $key): ?int
    {
        return preg_match('/\A[1-9]\d{0,18}\z/', $key) === 1 ? (int) $key : null;
    }

    private static function dayString(mixed $value): string
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }

    private static function scope(object $row): string
    {
        return data_get($row, 'site_id') . "\0" . data_get($row, 'language');
    }

    /**
     * @param  array<string, int>  $counts  busiest first
     * @return list<array{path: string, count: int}>
     */
    private function topNotFound(array $counts, int $limit): array
    {
        unset($counts[ActivitySource::OTHER]);
        $top = array_slice($counts, 0, $limit, true);

        return array_map(
            static fn (string|int $path, int $count): array => ['path' => (string) $path, 'count' => $count],
            array_keys($top),
            array_values($top),
        );
    }

    /**
     * Each page's or click name's count over the days, busiest first.
     *
     * @param  list<int>  $siteIds
     * @return array<string, int>
     */
    private function subjectCounts(array $siteIds, ?string $language, ActivityBucketSubjectEnum $type, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        if ($type === ActivityBucketSubjectEnum::NotFound) {
            return $this->notFoundCounts($siteIds, $language, $firstDay, $lastDay);
        }

        return $this->scopedSubjectCounts($siteIds, $language, $type, $firstDay, $lastDay)['counts'];
    }

    /**
     * Merge completed days and raw intervals before choosing display spellings and ranking.
     *
     * @param  list<int>  $siteIds
     * @return array<string, int>
     */
    private function notFoundCounts(array $siteIds, ?string $language, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $rolledUp = $this->completedDays(RollupActivitySubjectDaysAction::OWNER_PACKAGE, RollupActivitySubjectDaysAction::COLLECTOR_KEY, $firstDay, $lastDay);
        $rows = ActivitySubjectDay::query()
            ->whereIn('site_id', $siteIds)
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
            ->where('subject_type', ActivityBucketSubjectEnum::NotFound->value)
            ->whereIn('day', $rolledUp)
            ->select(['site_id', 'language', 'subject_key', 'count as total_count', 'day as last_seen_at'])
            ->toBase();

        foreach ($this->rawIntervals($firstDay, $lastDay, $rolledUp) as [$start, $end]) {
            $rows->unionAll(ActivityBucket::query()
                ->whereIn('site_id', $siteIds)
                ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
                ->where('subject_type', ActivityBucketSubjectEnum::NotFound->value)
                ->where('bucket_started_at', '>=', $start)
                ->where('bucket_started_at', '<', $end)
                ->select(['site_id', 'language', 'subject_key', 'count as total_count', 'bucket_started_at as last_seen_at'])
                ->toBase());
        }

        $counts = [];

        foreach (ActivityNotFoundCounts::query($rows)->get() as $row) {
            $path = (string) ($row->current_path ?? $row->subject_key);
            $counts[$path] = ($counts[$path] ?? 0) + (int) $row->total_count;
        }

        uksort($counts, static fn (string|int $a, string|int $b): int => [$counts[$b], (string) $a] <=> [$counts[$a], (string) $b]);

        return $counts;
    }

    /**
     * Each page's or click name's count over the days, busiest first, with the sites and
     * languages it was counted under. Both come from the same rows, so a rollup finishing
     * between two reads cannot leave a counted name without its scope.
     *
     * @param  list<int>  $siteIds
     * @return array{counts: array<string, int>, scopes: array<string, array<string, true>>}
     */
    private function scopedSubjectCounts(array $siteIds, ?string $language, ActivityBucketSubjectEnum $type, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $rolledUp = $this->completedDays(RollupActivitySubjectDaysAction::OWNER_PACKAGE, RollupActivitySubjectDaysAction::COLLECTOR_KEY, $firstDay, $lastDay);
        $counts = [];
        $scopes = [];
        $add = static function (object $row) use (&$counts, &$scopes): void {
            $key = (string) data_get($row, 'subject_key');
            $counts[$key] = ($counts[$key] ?? 0) + (int) data_get($row, 'total_count');
            $scopes[$key][self::scope($row)] = true;
        };

        if ($rolledUp !== []) {
            ActivitySubjectDay::query()
                ->whereIn('site_id', $siteIds)
                ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
                ->where('subject_type', $type->value)
                ->whereIn('day', $rolledUp)
                ->select(['site_id', 'language', 'subject_key'])
                ->selectRaw('SUM(count) AS total_count')
                ->groupBy(['site_id', 'language', 'subject_key'])
                ->toBase()
                ->get()
                ->each($add);
        }

        foreach ($this->rawIntervals($firstDay, $lastDay, $rolledUp) as [$start, $end]) {
            ActivityBucket::query()
                ->whereIn('site_id', $siteIds)
                ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
                ->where('subject_type', $type->value)
                ->where('bucket_started_at', '>=', $start)
                ->where('bucket_started_at', '<', $end)
                ->select(['site_id', 'language', 'subject_key'])
                ->selectRaw('SUM(count) AS total_count')
                ->groupBy(['site_id', 'language', 'subject_key'])
                ->toBase()
                ->get()
                ->each($add);
        }

        uksort($counts, static fn (string|int $a, string|int $b): int => [$counts[$b], (string) $a] <=> [$counts[$a], (string) $b]);

        return [
            'counts' => array_combine(array_map(strval(...), array_keys($counts)), array_values($counts)),
            'scopes' => array_combine(array_map(strval(...), array_keys($scopes)), array_values($scopes)),
        ];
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

    /**
     * Whether every day's page and click counts are known: rolled up, or with its raw buckets
     * all still held. The prune removes whole days, so every day from the oldest bucket on is
     * held whole, except a day whose start the prune before this release cut off: until the held
     * activity is settled that may be the oldest, and afterwards it is recorded as partial.
     */
    private function isWhollyCounted(CarbonImmutable $firstDay, CarbonImmutable $lastDay): bool
    {
        $rolledUp = array_flip($this->completedDays(RollupActivitySubjectDaysAction::OWNER_PACKAGE, RollupActivitySubjectDaysAction::COLLECTOR_KEY, $firstDay, $lastDay));
        $partial = array_flip($this->upgrade->partialBucketDays());
        $oldest = $this->retention->earliestBucket();
        $heldFrom = $oldest instanceof CarbonImmutable
            ? CarbonImmutable::parse(self::dayString($oldest), 'UTC')
            : $lastDay->addDay();

        if ($oldest instanceof CarbonImmutable && (isset($partial[$heldFrom->toDateString()]) || ! $this->upgrade->isComplete())) {
            $heldFrom = $heldFrom->addDay();
        }

        for ($day = $firstDay; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()) {
            if (isset($partial[$day->toDateString()]) || (! isset($rolledUp[$day->toDateString()]) && $day->lessThan($heldFrom))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The most views each page may have had over the days beyond those counted for it. A day's
     * page counts keep only its busiest pages for each site and language, with the rest summed as
     * other, so a page left out of a capped day had at most as many views as the least viewed page
     * kept for its own site and language that day, and none counted. Without this, a page that fell
     * outside the busiest on a day before the range would look as if it gained all its views. Only
     * the sites and languages the page was counted under in the range apply, so a busy site's cap
     * never hides a quiet site's trend.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, array<string, true>>  $pageScopes  each page's sites and languages in the range
     * @return array<string, int>
     */
    private function uncountedPageViews(array $siteIds, ?string $language, CarbonImmutable $firstDay, CarbonImmutable $lastDay, array $pageScopes): array
    {
        $rolledUp = $this->completedDays(RollupActivitySubjectDaysAction::OWNER_PACKAGE, RollupActivitySubjectDaysAction::COLLECTOR_KEY, $firstDay, $lastDay);

        if ($pageScopes === [] || $rolledUp === []) {
            return [];
        }

        $rows = fn (): Builder => ActivitySubjectDay::query()
            ->whereIn('site_id', $siteIds)
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
            ->where('subject_type', ActivityBucketSubjectEnum::PageView->value)
            ->whereIn('day', $rolledUp);
        $scopeDay = static fn (object $row): string => self::scope($row) . "\0" . self::dayString(data_get($row, 'day'));
        $capped = array_flip($rows()->where('subject_key', ActivitySource::OTHER)->toBase()->get(['site_id', 'language', 'day'])->map($scopeDay)->all());

        if ($capped === []) {
            return [];
        }

        // The least viewed page kept on each capped day, for each site and language.
        $least = [];

        foreach ($rows()
            ->where('subject_key', '!=', ActivitySource::OTHER)
            ->select(['site_id', 'language', 'day'])
            ->selectRaw('MIN(count) AS least_count')
            ->groupBy(['site_id', 'language', 'day'])
            ->toBase()
            ->get() as $row) {
            if (isset($capped[$scopeDay($row)])) {
                $least[self::scope($row)][self::dayString(data_get($row, 'day'))] = (int) data_get($row, 'least_count');
            }
        }

        $cappedDays = array_values(array_unique(array_merge(...array_map(array_keys(...), array_values($least)))));
        // Only pages counted under a capped site and language can be reduced, so only they are looked up.
        $keys = array_values(array_filter(
            array_map(strval(...), array_keys($pageScopes)),
            static fn (string $key): bool => array_intersect_key($pageScopes[$key], $least) !== [],
        ));
        $kept = [];

        foreach (array_chunk($keys, 500) as $chunk) {
            foreach ($rows()->whereIn('subject_key', $chunk)->whereIn('day', $cappedDays)->toBase()->get(['site_id', 'language', 'subject_key', 'day']) as $row) {
                $kept[$scopeDay($row) . "\0" . data_get($row, 'subject_key')] = true;
            }
        }

        $uncounted = [];

        foreach ($pageScopes as $key => $scopes) {
            foreach (array_keys($scopes) as $scope) {
                foreach ($least[$scope] ?? [] as $day => $views) {
                    if (! isset($kept[$scope . "\0" . $day . "\0" . $key])) {
                        $uncounted[$key] = ($uncounted[$key] ?? 0) + $views;
                    }
                }
            }
        }

        return $uncounted;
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
            ->map(static fn (mixed $day): string => self::dayString($day))
            ->all()));
    }

    /**
     * The first day whose visitor markers are all still held. The prune removes whole days, so
     * every day from the oldest marker on is held whole, past the retention too while the prune
     * has not run, and is counted exactly from its markers.
     */
    private function visitorsHeldFrom(CarbonImmutable $lastDay): CarbonImmutable
    {
        $oldest = ActivityVisitor::query()->min('day');

        return $oldest === null ? $lastDay->addDay() : CarbonImmutable::parse(self::dayString($oldest), 'UTC');
    }

    /**
     * Visitor-days from the daily rollups of the days that have one.
     *
     * @param  list<int>  $siteIds
     */
    private function rolledUpVisitorDays(array $siteIds, ?string $language, CarbonImmutable $firstDay, CarbonImmutable $lastDay): int
    {
        $rolledUp = $this->completedDays(ActivityVisitorsDailyMetricsCollector::OWNER_PACKAGE, ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY, $firstDay, $lastDay);

        if ($rolledUp === []) {
            return 0;
        }

        $rows = MetricDailyRollup::query()
            ->where('owner_package', ActivityVisitorsDailyMetricsCollector::OWNER_PACKAGE)
            ->where('collector_key', ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY)
            ->whereIn('site_id', $siteIds)
            ->whereDate('day', '>=', $firstDay->toDateString())
            ->whereDate('day', '<=', $lastDay->toDateString())
            ->when(
                $language !== null,
                fn (Builder $query): Builder => $query
                    ->where('metric_key', ActivityVisitorsDailyMetricsCollector::UNIQUE_VISITORS_METRIC)
                    ->where('language', $language),
                fn (Builder $query): Builder => $query->whereIn('metric_key', [
                    ActivityVisitorsDailyMetricsCollector::SITE_UNIQUE_VISITORS_METRIC,
                    ActivityVisitorsDailyMetricsCollector::UNIQUE_VISITORS_METRIC,
                ]),
            )
            ->get(['day', 'site_id', 'metric_key', 'value'])
            ->filter(static fn (MetricDailyRollup $rollup): bool => in_array($rollup->day->format('Y-m-d'), $rolledUp, true));

        if ($language !== null) {
            return (int) $rows->sum(static fn (MetricDailyRollup $rollup): int => (int) $rollup->value);
        }

        // Per site and day, the site figure when the day has one, else its languages added up.
        return (int) $rows
            ->groupBy(static fn (MetricDailyRollup $rollup): string => $rollup->site_id . '|' . $rollup->day->format('Y-m-d'))
            ->sum(static function (Collection $day): int {
                $site = $day->where('metric_key', ActivityVisitorsDailyMetricsCollector::SITE_UNIQUE_VISITORS_METRIC);

                return (int) ($site->isNotEmpty() ? $site : $day)->sum(static fn (MetricDailyRollup $rollup): int => (int) $rollup->value);
            });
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
     * first. A page needs at least two views in the range to trend. None trend when either
     * period is not counted in full, given as null. A page's gain is the least it can be: its
     * views before may include up to $uncountedBefore more, counted under other.
     *
     * @param  array<string, int>  $pages
     * @param  array<string, int>|null  $previousPages
     * @param  array<string, int>  $uncountedBefore
     * @return list<array{pageUrlId: int, count: int, change: int}>
     */
    private function trendingPages(array $pages, ?array $previousPages, array $uncountedBefore, int $limit): array
    {
        if ($previousPages === null) {
            return [];
        }

        $changes = [];

        foreach ($pages as $key => $count) {
            $change = $count - ($previousPages[$key] ?? 0) - ($uncountedBefore[$key] ?? 0);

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
