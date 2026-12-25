<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Data\Dashboard\DashboardAnalyticsSnapshotData;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivitySource;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class BuildDashboardAnalyticsSnapshotAction
{
    /** Rollup values are stored as text, and PostgreSQL does not add text up. The metrics read here are whole counts. */
    private const string ROLLUP_COUNT = 'CAST(value AS DECIMAL(38, 0))';

    public function __construct(private readonly ReadActivityRangeAction $range) {}

    public function handle(Authenticatable $actor, string $period, ?int $siteId = null, ?string $language = null): DashboardAnalyticsSnapshotData
    {
        $end = CarbonImmutable::now('UTC');
        $days = $this->periodDays($period);
        $start = $end->subDays($days);
        $todayStart = $end->startOfDay();
        $rawPageViews = $this->authorizedActivityQuery($actor, $siteId)
            ->whereBetween('bucket_started_at', [$start, $end])
            ->where('subject_type', ActivityBucketSubjectEnum::PageView->value)
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language));
        $rawCurrentDayViews = (int) (clone $rawPageViews)
            ->where('bucket_started_at', '>=', max($start, $todayStart))
            ->sum('count');
        $rollupViews = $days > 1
            ? $this->rollupSum($actor, ActivityBucketsDailyMetricsCollector::PAGE_VIEWS_METRIC, $start, $todayStart, $siteId, $language)
            : 0;
        $totalViews = $rollupViews > 0 ? $rawCurrentDayViews + $rollupViews : (int) (clone $rawPageViews)->sum('count');
        $recentViews = (int) (clone $rawPageViews)
            ->where('bucket_started_at', '>=', $end->subDay())
            ->sum('count');
        // The current five-minute bucket and the two before it: the last 10 to 15 minutes.
        $liveViews = (int) (clone $rawPageViews)
            ->where('bucket_started_at', '>=', RecordActivityBucketAction::bucketStart($end)->subMinutes(10))
            ->sum('count');
        $activePages = (int) (clone $rawPageViews)->distinct('subject_key')->count('subject_key');

        // The ranked lists cover the period's whole UTC days, today included: a 1-day period
        // reads today, a 30-day period today and the 29 days before. Core keeps a daily count
        // per page and click name, so they reach back past the raw buckets' few days.
        $range = $this->range->execute(
            $this->visibleSiteIds($actor, $siteId),
            $language,
            $todayStart->subDays($days - 1),
            $todayStart,
            $this->topLimit(),
        );
        $pageUrls = $this->visiblePageUrls($actor, [
            ...array_column($range->topPages, 'pageUrlId'),
            ...array_column($range->trendingPages, 'pageUrlId'),
            ...array_column($range->topClicks, 'pageUrlId'),
        ]);
        $topPages = array_map(static fn (array $page): array => [
            'url' => $pageUrls[$page['pageUrlId']] ?? '/',
            'count' => $page['count'],
        ], $range->topPages);
        $trendingPages = array_map(static fn (array $page): array => [
            'url' => $pageUrls[$page['pageUrlId']] ?? '/',
            'count' => $page['count'],
            'change' => $page['change'],
        ], $range->trendingPages);

        // Live dashboard values use the selected rolling window through now.
        // Audience cards intentionally use separate, equal complete UTC days
        // so their visitor and views-per-visitor comparisons are meaningful.
        $audienceEnd = $todayStart;
        $audienceStart = $audienceEnd->subDays($days);
        $previousAudienceStart = $audienceStart->subDays($days);
        $visitorDays = $this->visitorDays($actor, $audienceStart, $audienceEnd, $siteId, $language);
        $previousVisitorDays = $this->visitorDays($actor, $previousAudienceStart, $audienceStart, $siteId, $language);
        $audienceViews = $this->audiencePageViews($actor, $audienceStart, $audienceEnd, $siteId, $language);
        $previousAudienceViews = $this->audiencePageViews($actor, $previousAudienceStart, $audienceStart, $siteId, $language);
        $hasPreviousAudiencePeriod = $previousVisitorDays > 0 || $previousAudienceViews > 0;

        $rawSearches = null;
        $searches = 0;
        $topSearchTerms = [];

        if (AdminSettings::instance()->analytics_search_collection_enabled) {
            $rawSearches = $this->authorizedActivityQuery($actor, $siteId)
                ->whereBetween('bucket_started_at', [$start, $end])
                ->where('subject_type', ActivityBucketSubjectEnum::SearchTerm->value)
                ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language));
            $rollupSearches = $days > 1
                ? $this->rollupSum($actor, ActivityBucketsDailyMetricsCollector::SEARCHES_METRIC, $start, $todayStart, $siteId, $language)
                : 0;
            $searches = $rollupSearches > 0
                ? $rollupSearches + (int) (clone $rawSearches)->where('bucket_started_at', '>=', max($start, $todayStart))->sum('count')
                : (int) (clone $rawSearches)->sum('count');
            $topSearchTerms = array_values((clone $rawSearches)
                ->select('subject_key')
                ->selectRaw('SUM(count) AS total_count')
                ->groupBy('subject_key')
                ->orderByDesc('total_count')
                ->limit($this->topLimit())
                ->toBase()
                ->get()
                ->map(static fn (object $row): array => [
                    'term' => (string) data_get($row, 'subject_key'),
                    'count' => (int) data_get($row, 'total_count'),
                ])
                ->all());
        }

        $rawClicks = $this->authorizedActivityQuery($actor, $siteId)
            ->whereBetween('bucket_started_at', [$start, $end])
            ->where('subject_type', ActivityBucketSubjectEnum::Click->value)
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language));
        $rollupClicks = $days > 1
            ? $this->rollupSum($actor, ActivityBucketsDailyMetricsCollector::CLICKS_METRIC, $start, $todayStart, $siteId, $language)
            : 0;
        $clicks = $rollupClicks > 0
            ? $rollupClicks + (int) (clone $rawClicks)->where('bucket_started_at', '>=', max($start, $todayStart))->sum('count')
            : (int) (clone $rawClicks)->sum('count');
        $topClicks = $this->topClicks($range->topClicks, $pageUrls);
        $topSources = array_map(fn (array $source): array => [
            'type' => $source['type'],
            'name' => $source['name'],
            'label' => $this->sourceLabel(ActivitySourceTypeEnum::from($source['type']), $source['name']),
            'count' => $source['count'],
        ], $range->topSources);

        $trend = $this->trend($rawPageViews, $rawSearches, $actor, $start, $todayStart, $days, $siteId, $language);
        $recentRows = (clone $rawPageViews)
            ->latest('bucket_started_at')
            ->limit(20)
            ->toBase()
            ->get(['bucket_started_at', 'subject_key', 'count']);
        $recentUrls = SiteAccess::forActor($actor)->query(PageUrl::class)
            ->whereIn('id', $recentRows->pluck('subject_key')->map(static fn (mixed $id): int => (int) $id))
            ->pluck('url', 'id');
        $recentActivity = array_values($recentRows->map(static fn (object $row): array => [
            'label' => (string) ($recentUrls[(int) data_get($row, 'subject_key')] ?? '/'),
            'count' => (int) data_get($row, 'count'),
            'at' => (string) data_get($row, 'bucket_started_at'),
        ])->all());

        $freshThrough = (clone $rawPageViews)->max('bucket_started_at');

        return new DashboardAnalyticsSnapshotData(
            totalViews: $totalViews,
            recentViews: $recentViews,
            searches: $searches,
            activePages: $activePages,
            visitorDays: $visitorDays,
            previousVisitorDays: $previousVisitorDays,
            audienceViews: $audienceViews,
            previousAudienceViews: $previousAudienceViews,
            hasPreviousAudiencePeriod: $hasPreviousAudiencePeriod,
            trend: $trend,
            topPages: $topPages,
            trendingPages: $trendingPages,
            topSearchTerms: $topSearchTerms,
            clicks: $clicks,
            topClicks: $topClicks,
            recentActivity: $recentActivity,
            freshThrough: $freshThrough instanceof DateTimeInterface
                ? CarbonImmutable::instance($freshThrough)
                : (is_string($freshThrough) ? CarbonImmutable::parse($freshThrough, 'UTC') : null),
            collecting: AdminSettings::instance()->analytics_collection_enabled,
            liveViews: $liveViews,
            topSources: $topSources,
            audienceDays: $days,
        );
    }

    /** @return array<string, int> Views per complete UTC day within the authorised scope. */
    public function dailyViews(Authenticatable $actor, CarbonImmutable $start, CarbonImmutable $end, ?int $siteId, ?string $language): array
    {
        $evaluator = resolve(DashboardSiteEvaluator::class);
        $views = [];
        foreach ($evaluator->siteIds($actor, $siteId) as $candidate) {
            if (! resolve(CanViewWorkFirstAnalyticsAction::class)->handle($actor, $candidate)) {
                continue;
            }

            $siteViews = $evaluator->run($actor, $candidate, fn (): array => $this->dailyViewsForSite($actor, $start, $end, $candidate, $language));
            foreach ($siteViews as $day => $count) {
                $views[$day] = ($views[$day] ?? 0) + $count;
            }
        }

        return $views;
    }

    /** @return array<string, int> */
    private function dailyViewsForSite(Authenticatable $actor, CarbonImmutable $start, CarbonImmutable $end, int $siteId, ?string $language): array
    {
        $raw = $this->authorizedActivityQuery($actor, $siteId)
            ->where('bucket_started_at', '>=', $start)->where('bucket_started_at', '<', $end)
            ->where('subject_type', ActivityBucketSubjectEnum::PageView->value)
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language));
        $trend = $this->trend($raw, null, $actor, $start, $end, 2, $siteId, $language);

        $views = [];
        foreach ($trend as $row) {
            $views[substr($row['bucket'], 0, 10)] = $row['views'];
        }

        return $views;
    }

    /**
     * The most clicked controls, each with the page it was on. A click on a page the actor
     * cannot see is left out.
     *
     * @param  list<array{pageUrlId: int, name: string, count: int}>  $clicks
     * @param  array<int, string>  $pageUrls
     * @return list<array{page: string, name: string, label: string, count: int}>
     */
    private function topClicks(array $clicks, array $pageUrls): array
    {
        $visible = [];

        foreach ($clicks as $click) {
            if (! isset($pageUrls[$click['pageUrlId']])) {
                continue;
            }

            $visible[] = [
                'page' => $pageUrls[$click['pageUrlId']],
                'name' => $click['name'],
                'label' => $this->clickLabel($click['name']),
                'count' => $click['count'],
            ];
        }

        return $visible;
    }

    /**
     * The sites whose activity the actor may read: the chosen site when the actor may see it,
     * otherwise every site the actor may see.
     *
     * @return list<int>
     */
    private function visibleSiteIds(Authenticatable $actor, ?int $siteId): array
    {
        $sites = SiteAccess::forActor($actor)->query(Site::class);

        if ($siteId !== null) {
            $site = $sites->find($siteId);

            return $site instanceof Site && SiteAccess::forActor($actor)->can($site) ? [$siteId] : [];
        }

        return array_values(array_map(intval(...), $sites->pluck('id')->all()));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function visiblePageUrls(Authenticatable $actor, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return SiteAccess::forActor($actor)->query(PageUrl::class)
            ->whereIn('id', array_values(array_unique($ids)))
            ->pluck('url', 'id')
            ->mapWithKeys(static fn (mixed $url, mixed $id): array => [(int) $id => (string) $url])
            ->all();
    }

    private function sourceLabel(ActivitySourceTypeEnum $type, string $name): string
    {
        if ($name === ActivitySource::OTHER) {
            return match ($type) {
                ActivitySourceTypeEnum::Referrer => (string) __('capell-admin::dashboard.analytics_source_other_referrer'),
                ActivitySourceTypeEnum::Campaign => (string) __('capell-admin::dashboard.analytics_source_other_campaign'),
            };
        }

        if ($type === ActivitySourceTypeEnum::Referrer) {
            return $name;
        }

        return implode(' / ', array_filter(
            ActivitySource::campaignParts($name),
            static fn (string $part): bool => $part !== '',
        ));
    }

    private function clickLabel(string $name): string
    {
        return match (true) {
            str_starts_with($name, 'track:') => substr($name, strlen('track:')),
            str_starts_with($name, 'external:') => (string) __('capell-admin::dashboard.analytics_click_external', ['host' => substr($name, strlen('external:'))]),
            $name === 'button' => (string) __('capell-admin::dashboard.analytics_click_button'),
            $name === 'link' => (string) __('capell-admin::dashboard.analytics_click_link'),
            $name === 'mailto' => (string) __('capell-admin::dashboard.analytics_click_mailto'),
            $name === 'tel' => (string) __('capell-admin::dashboard.analytics_click_tel'),
            default => $name,
        };
    }

    /**
     * @param  Builder<ActivityBucket>  $rawQuery
     * @param  Builder<ActivityBucket>|null  $rawSearches
     * @return list<array{bucket: string, views: int, searches: int}>
     */
    private function trend(Builder $rawQuery, ?Builder $rawSearches, Authenticatable $actor, CarbonImmutable $start, CarbonImmutable $todayStart, int $days, ?int $siteId, ?string $language): array
    {
        $expression = $days === 1
            ? 'bucket_started_at'
            : match (CapellDatabase::for()->family()) {
                DatabaseFamily::MySql, DatabaseFamily::MariaDb => 'DATE(bucket_started_at)',
                DatabaseFamily::PostgreSql => 'CAST(bucket_started_at AS DATE)',
                default => 'date(bucket_started_at)',
            };
        $raw = (clone $rawQuery)
            ->selectRaw($expression . ' AS bucket')
            ->selectRaw('SUM(count) AS total_count')
            ->groupByRaw($expression)
            ->orderBy('bucket')
            ->toBase()
            ->get();
        $byDay = [];

        foreach ($raw as $row) {
            $day = (string) data_get($row, 'bucket');
            $byDay[$day] = ['bucket' => $day, 'views' => (int) data_get($row, 'total_count'), 'searches' => 0];
        }

        if ($rawSearches instanceof Builder) {
            $rawSearchRows = (clone $rawSearches)
                ->selectRaw($expression . ' AS bucket')
                ->selectRaw('SUM(count) AS total_count')
                ->groupByRaw($expression)
                ->orderBy('bucket')
                ->toBase()
                ->get();

            foreach ($rawSearchRows as $row) {
                $day = (string) data_get($row, 'bucket');
                $byDay[$day] ??= ['bucket' => $day, 'views' => 0, 'searches' => 0];
                $byDay[$day]['searches'] = (int) data_get($row, 'total_count');
            }
        }

        if ($days > 1) {
            $rollups = $this->rollupQuery($actor, ActivityBucketsDailyMetricsCollector::PAGE_VIEWS_METRIC, $start, $todayStart, $siteId, $language)
                ->select('day')
                ->selectRaw('SUM(' . self::ROLLUP_COUNT . ') AS total_count')
                ->groupBy('day')
                ->orderBy('day')
                ->toBase()
                ->get();

            foreach ($rollups as $row) {
                $day = (string) data_get($row, 'day');
                $byDay[$day] ??= ['bucket' => $day, 'views' => 0, 'searches' => 0];
                $byDay[$day]['views'] = (int) data_get($row, 'total_count');
            }

            if ($rawSearches instanceof Builder) {
                $searchRollups = $this->rollupQuery($actor, ActivityBucketsDailyMetricsCollector::SEARCHES_METRIC, $start, $todayStart, $siteId, $language)
                    ->select('day')
                    ->selectRaw('SUM(' . self::ROLLUP_COUNT . ') AS total_count')
                    ->groupBy('day')
                    ->orderBy('day')
                    ->toBase()
                    ->get();

                foreach ($searchRollups as $row) {
                    $day = (string) data_get($row, 'day');
                    $byDay[$day] ??= ['bucket' => $day, 'views' => 0, 'searches' => 0];
                    $byDay[$day]['searches'] = (int) data_get($row, 'total_count');
                }
            }
        }

        ksort($byDay);

        return array_values($byDay);
    }

    /**
     * The visitor-days of the whole UTC days from the start up to the end, read by Core's range
     * reader so the dashboard and any package that reports them agree. Older days come from the
     * daily rollups, so the previous period is counted after its visitor markers are pruned.
     */
    private function visitorDays(Authenticatable $actor, CarbonImmutable $start, CarbonImmutable $end, ?int $siteId, ?string $language): int
    {
        return $this->range->visitorDays($this->visibleSiteIds($actor, $siteId), $language, $start, $end->subDay());
    }

    private function audiencePageViews(Authenticatable $actor, CarbonImmutable $start, CarbonImmutable $end, ?int $siteId, ?string $language): int
    {
        $rollupViews = $this->rollupSum($actor, ActivityBucketsDailyMetricsCollector::PAGE_VIEWS_METRIC, $start, $end, $siteId, $language);

        if ($rollupViews > 0) {
            return $rollupViews;
        }

        return (int) $this->authorizedActivityQuery($actor, $siteId)
            ->where('bucket_started_at', '>=', $start)
            ->where('bucket_started_at', '<', $end)
            ->where('subject_type', ActivityBucketSubjectEnum::PageView->value)
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
            ->sum('count');
    }

    private function rollupSum(Authenticatable $actor, string $metric, CarbonImmutable $start, CarbonImmutable $end, ?int $siteId, ?string $language): int
    {
        return (int) $this->rollupQuery($actor, $metric, $start, $end, $siteId, $language)
            ->sum(DB::raw(self::ROLLUP_COUNT));
    }

    /** @return Builder<MetricDailyRollup> */
    private function rollupQuery(Authenticatable $actor, string $metric, CarbonImmutable $start, CarbonImmutable $end, ?int $siteId, ?string $language): Builder
    {
        return $this->authorizedQuery($actor, MetricDailyRollup::class, $siteId)
            ->where('owner_package', ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE)
            ->where('collector_key', ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY)
            ->where('metric_key', $metric)
            ->whereDate('day', '>=', $start->toDateString())
            ->whereDate('day', '<', $end->toDateString())
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language));
    }

    /** @return Builder<ActivityBucket> */
    private function authorizedActivityQuery(Authenticatable $actor, ?int $siteId): Builder
    {
        return $this->authorizedQuery($actor, ActivityBucket::class, $siteId);
    }

    /**
     * A query for the sites the actor may see, narrowed to one site when it is chosen. A chosen
     * site the actor may not see matches nothing.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return Builder<TModel>
     */
    private function authorizedQuery(Authenticatable $actor, string $model, ?int $siteId): Builder
    {
        $query = SiteAccess::forActor($actor)->query($model);

        if ($siteId !== null) {
            $site = SiteAccess::forActor($actor)->query(Site::class)->find($siteId);

            return ! $site instanceof Site || ! SiteAccess::forActor($actor)->can($site)
                ? $query->whereRaw('1 = 0')
                : $query->where('site_id', $siteId);
        }

        return $query;
    }

    private function periodDays(string $period): int
    {
        return ResolveDashboardPeriodWindowsAction::make()->rollingDays($period);
    }

    private function topLimit(): int
    {
        return max(1, min(100, AdminSettings::instance()->analytics_top_n_limit));
    }
}
