<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Data\Dashboard\DashboardAnalyticsSnapshotData;
use Capell\Admin\Settings\AdminSettings;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityClickSubject;
use Capell\Core\Support\Activity\ActivitySource;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class BuildDashboardAnalyticsSnapshotAction
{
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

        $topPageRows = (clone $rawPageViews)
            ->select('subject_key')
            ->selectRaw('SUM(count) AS total_count')
            ->groupBy('subject_key')
            ->orderByDesc('total_count')
            ->limit($this->topLimit())
            ->toBase()
            ->get();
        $pageUrls = SiteAccess::forActor($actor)->query(PageUrl::class)
            ->whereIn('id', $topPageRows->pluck('subject_key')->map(static fn (mixed $id): int => (int) $id))
            ->pluck('url', 'id');
        $topPages = array_values($topPageRows->map(static fn (object $row): array => [
            'url' => (string) ($pageUrls[(int) data_get($row, 'subject_key')] ?? '/'),
            'count' => (int) data_get($row, 'total_count'),
        ])->all());
        $trendingPages = $this->trendingPages($rawPageViews, $actor, $start, $days, $siteId, $language);

        // Live dashboard values use the selected rolling window through now.
        // Audience cards intentionally use separate, equal complete UTC days
        // so their visitor and views-per-visitor comparisons are meaningful.
        $audienceEnd = $todayStart;
        $audienceStart = $audienceEnd->subDays($days);
        $previousAudienceStart = $audienceStart->subDays($days);
        $visitors = $this->visitors($actor, $audienceStart, $audienceEnd, $siteId, $language);
        $previousVisitors = $this->visitors($actor, $previousAudienceStart, $audienceStart, $siteId, $language);
        $audienceViews = $this->audiencePageViews($actor, $audienceStart, $audienceEnd, $siteId, $language);
        $previousAudienceViews = $this->audiencePageViews($actor, $previousAudienceStart, $audienceStart, $siteId, $language);
        $hasPreviousAudiencePeriod = $previousVisitors > 0 || $previousAudienceViews > 0;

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
        $topClicks = $this->topClicks($rawClicks, $actor);
        $topSources = $this->topSources($actor, $end, $days, $siteId, $language);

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
            visitors: $visitors,
            previousVisitors: $previousVisitors,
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
        );
    }

    /**
     * The most clicked controls, each with the page it was on. A bucket whose key is not a
     * valid click subject, or whose page the actor cannot see, is left out, and the next rows
     * fill its place so the list is not cut short.
     *
     * @param  Builder<ActivityBucket>  $rawClicks
     * @return list<array{page: string, name: string, label: string, count: int}>
     */
    private function topClicks(Builder $rawClicks, Authenticatable $actor): array
    {
        $limit = $this->topLimit();
        $ranked = (clone $rawClicks)
            ->select('subject_key')
            ->selectRaw('SUM(count) AS total_count')
            ->groupBy('subject_key')
            ->orderByDesc('total_count')
            ->orderBy('subject_key');
        $clicks = [];
        $offset = 0;

        do {
            $rows = (clone $ranked)->offset($offset)->limit($limit)->toBase()->get();
            $offset += $limit;
            $subjects = $rows->mapWithKeys(static fn (object $row): array => [
                (string) data_get($row, 'subject_key') => ActivityClickSubject::parse((string) data_get($row, 'subject_key')),
            ]);
            $pageUrls = SiteAccess::forActor($actor)->query(PageUrl::class)
                ->whereIn('id', $subjects->filter()->pluck('pageUrlId')->unique()->values())
                ->pluck('url', 'id');

            foreach ($rows as $row) {
                $subject = $subjects[(string) data_get($row, 'subject_key')] ?? null;
                $page = $subject === null ? null : ($pageUrls[$subject['pageUrlId']] ?? null);

                if ($subject === null) {
                    continue;
                }

                if (! is_string($page)) {
                    continue;
                }

                if (count($clicks) === $limit) {
                    break 2;
                }

                $clicks[] = [
                    'page' => $page,
                    'name' => $subject['name'],
                    'label' => $this->clickLabel($subject['name']),
                    'count' => (int) data_get($row, 'total_count'),
                ];
            }
        } while ($rows->count() === $limit && count($clicks) < $limit);

        return $clicks;
    }

    /**
     * Where visits arrived from over the period's UTC days, today included: a 1-day period
     * reads today, a 7-day period today and the six days before. Sources are daily totals,
     * so the window is whole days rather than the rolling window the page views use.
     *
     * @return list<array{type: string, name: string, label: string, count: int}>
     */
    private function topSources(Authenticatable $actor, CarbonImmutable $end, int $days, ?int $siteId, ?string $language): array
    {
        $rows = $this->authorizedQuery($actor, ActivitySourceDay::class, $siteId)
            // A plain comparison on the date column, so the database can use its day index.
            ->where('day', '>', $end->subDays($days)->toDateString())
            ->where('day', '<=', $end->toDateString())
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
            ->select(['source_type', 'source_key'])
            ->selectRaw('SUM(count) AS total_count')
            ->groupBy('source_type', 'source_key')
            ->orderByDesc('total_count')
            ->orderBy('source_type')
            ->orderBy('source_key')
            ->limit($this->topLimit())
            ->toBase()
            ->get();
        $sources = [];

        foreach ($rows as $row) {
            $type = ActivitySourceTypeEnum::tryFrom((string) data_get($row, 'source_type'));

            if (! $type instanceof ActivitySourceTypeEnum) {
                continue;
            }

            $name = (string) data_get($row, 'source_key');
            $sources[] = [
                'type' => $type->value,
                'name' => $name,
                'label' => $this->sourceLabel($type, $name),
                'count' => (int) data_get($row, 'total_count'),
            ];
        }

        return $sources;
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
                ->selectRaw('SUM(value) AS total_count')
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
                    ->selectRaw('SUM(value) AS total_count')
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
     * Compare the selected period with its immediately preceding equivalent period.
     * This intentionally returns an empty list when the short-lived bucket window
     * no longer contains the comparison period.
     *
     * @param  Builder<ActivityBucket>  $currentQuery
     * @return list<array{url: string, count: int, change: int}>
     */
    private function trendingPages(Builder $currentQuery, Authenticatable $actor, CarbonImmutable $start, int $days, ?int $siteId, ?string $language): array
    {
        $previousStart = $start->subDays($days);
        $previousQuery = $this->authorizedActivityQuery($actor, $siteId)
            ->whereBetween('bucket_started_at', [$previousStart, $start])
            ->where('subject_type', ActivityBucketSubjectEnum::PageView->value)
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language));
        $current = (clone $currentQuery)
            ->select('subject_key')
            ->selectRaw('SUM(count) AS total_count')
            ->groupBy('subject_key')
            ->pluck('total_count', 'subject_key');
        $previous = $previousQuery
            ->select('subject_key')
            ->selectRaw('SUM(count) AS total_count')
            ->groupBy('subject_key')
            ->pluck('total_count', 'subject_key');

        if ($previous->isEmpty()) {
            return [];
        }

        $keys = $current->keys()->merge($previous->keys())->unique()->values();
        $pageUrls = SiteAccess::forActor($actor)->query(PageUrl::class)->whereIn('id', $keys->map(static fn (mixed $id): int => (int) $id))->pluck('url', 'id');

        return array_values($keys
            ->map(static function (mixed $key) use ($current, $previous, $pageUrls): ?array {
                $currentCount = (int) ($current[(string) $key] ?? $current[(int) $key] ?? 0);
                $previousCount = (int) ($previous[(string) $key] ?? $previous[(int) $key] ?? 0);
                $change = $currentCount - $previousCount;

                return $currentCount < 2 || $change <= 0
                    ? null
                    : [
                        'url' => (string) ($pageUrls[(int) $key] ?? '/'),
                        'count' => $currentCount,
                        'change' => $change,
                    ];
            })
            ->filter()
            ->sortByDesc('change')
            ->take($this->topLimit())
            ->values()
            ->all());
    }

    /**
     * Counted distinct from the retained visitor-day rows rather than summed
     * from the daily rollups, so a scope that reports on several days at once
     * cannot double-count within a day. Across days the hash rotates by design,
     * so a returning visitor counts once per day — see the snapshot DTO.
     */
    private function visitors(Authenticatable $actor, CarbonImmutable $start, CarbonImmutable $end, ?int $siteId, ?string $language): int
    {
        return (int) $this->authorizedVisitorQuery($actor, $siteId)
            ->where('first_seen_at', '>=', $start)
            ->where('first_seen_at', '<', $end)
            ->when($language !== null, fn (Builder $query): Builder => $query->where('language', $language))
            ->distinct()
            ->count('visitor_hash');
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

    /** @return Builder<ActivityVisitor> */
    private function authorizedVisitorQuery(Authenticatable $actor, ?int $siteId): Builder
    {
        return $this->authorizedQuery($actor, ActivityVisitor::class, $siteId);
    }

    private function rollupSum(Authenticatable $actor, string $metric, CarbonImmutable $start, CarbonImmutable $end, ?int $siteId, ?string $language): int
    {
        return (int) $this->rollupQuery($actor, $metric, $start, $end, $siteId, $language)->sum('value');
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
