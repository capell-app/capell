<?php

declare(strict_types=1);

namespace Capell\Core\Support\Metrics;

use Capell\Core\Contracts\Metrics\CollectsDailyMetrics;
use Capell\Core\Data\Metrics\MetricCollectionResultData;
use Capell\Core\Data\Metrics\MetricDefinitionData;
use Capell\Core\Data\Metrics\MetricGovernanceData;
use Capell\Core\Data\Metrics\MetricIdentityData;
use Capell\Core\Data\Metrics\MetricRepresentationData;
use Capell\Core\Data\Metrics\MetricSampleData;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Data\Metrics\MetricSemanticsData;
use Capell\Core\Data\Metrics\MetricValueData;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Metrics\MetricAggregation;
use Capell\Core\Enums\Metrics\MetricBackfillPolicy;
use Capell\Core\Enums\Metrics\MetricCollectionStatus;
use Capell\Core\Enums\Metrics\MetricGapPolicy;
use Capell\Core\Enums\Metrics\MetricScopeType;
use Capell\Core\Enums\Metrics\MetricSemantic;
use Capell\Core\Enums\Metrics\MetricSensitivity;
use Capell\Core\Enums\Metrics\MetricSource;
use Capell\Core\Enums\Metrics\MetricValueType;
use Capell\Core\Enums\Metrics\MetricVisibility;
use Capell\Core\Enums\MetricUnitEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityRawRetention;
use Carbon\CarbonImmutable;
use RuntimeException;

final class ActivityBucketsDailyMetricsCollector implements CollectsDailyMetrics
{
    public const string OWNER_PACKAGE = 'capell-app/core';

    public const string COLLECTOR_KEY = 'activity';

    public const string PAGE_VIEWS_METRIC = 'page_views';

    public const string SEARCHES_METRIC = 'searches';

    public const string CLICKS_METRIC = 'clicks';

    public function __construct(private readonly ActivityRawRetention $retention) {}

    /** @return list<MetricDefinitionData> */
    public function definitions(): array
    {
        return [
            $this->definition(self::PAGE_VIEWS_METRIC, 'Page views observed'),
            $this->definition(self::SEARCHES_METRIC, 'Searches observed'),
            $this->definition(self::CLICKS_METRIC, 'Clicks observed'),
        ];
    }

    /**
     * @param  list<MetricScopeData>  $scopes
     */
    public function collect(string $day, array $scopes): MetricCollectionResultData
    {
        // A day that is not over is not counted, and a day whose buckets are gone keeps its
        // stored totals: counting what is left would replace them with less.
        $refusal = $this->retention->bucketRollupRefusal($day, self::OWNER_PACKAGE, self::COLLECTOR_KEY);

        if ($refusal !== null) {
            return new MetricCollectionResultData(
                status: MetricCollectionStatus::Failed,
                day: $day,
                coveredScopes: [],
                samples: [],
                sourceWatermark: null,
                sourceChecksum: null,
                reason: $refusal,
            );
        }

        $siteIds = $this->siteIds($scopes);
        // A completed run is what lets the prune remove the day's buckets, so it must count all
        // of them: a site or language left out would be removed uncounted.
        $uncounted = array_diff(
            $this->retention->heldBucketScopes($day),
            array_map(static fn (MetricScopeData $scope): string => $siteIds[$scope->siteUuid] . ':' . $scope->language, $scopes),
        );

        if ($uncounted !== []) {
            return new MetricCollectionResultData(
                status: MetricCollectionStatus::Failed,
                day: $day,
                coveredScopes: [],
                samples: [],
                sourceWatermark: null,
                sourceChecksum: null,
                reason: sprintf('%s was not rolled up, because it holds activity buckets for %d site and language pair(s) that were not asked for. Counted without them, the prune would remove their buckets uncounted.', $day, count($uncounted)),
            );
        }

        // With no scopes and nothing held there is nothing to count, and a completed run must
        // cover something.
        if ($scopes === []) {
            return new MetricCollectionResultData(
                status: MetricCollectionStatus::Unsupported,
                day: $day,
                coveredScopes: [],
                samples: [],
                sourceWatermark: null,
                sourceChecksum: null,
                reason: 'No site-language scopes were supplied.',
            );
        }

        $definitions = collect($this->definitions())->keyBy(
            static fn (MetricDefinitionData $definition): string => $definition->identity->metricKey,
        );
        $samples = [];
        $checksum = [];
        $minBucket = null;
        $maxBucket = null;
        // A rollup from before the earliest bucket was recorded may have counted rows pruned
        // since, so none of its saved totals falls.
        $floor = $this->retention->bucketFloor($day, self::OWNER_PACKAGE, self::COLLECTOR_KEY);
        $floored = false;

        foreach ($scopes as $scope) {
            $start = CarbonImmutable::parse($day . ' ' . $scope->dayStartsAt, $scope->timezone);
            $end = $start->addDay();
            $siteId = $siteIds[$scope->siteUuid];

            foreach ([
                self::PAGE_VIEWS_METRIC => ActivityBucketSubjectEnum::PageView,
                self::SEARCHES_METRIC => ActivityBucketSubjectEnum::SearchTerm,
                self::CLICKS_METRIC => ActivityBucketSubjectEnum::Click,
            ] as $metricKey => $subjectType) {
                $count = (int) ActivityBucket::query()
                    ->where('site_id', $siteId)
                    ->where('language', $scope->language)
                    ->where('subject_type', $subjectType)
                    ->where('bucket_started_at', '>=', $start->utc())
                    ->where('bucket_started_at', '<', $end->utc())
                    ->sum('count');
                $saved = $floor[$scope->key()][$metricKey] ?? 0;

                if ($saved > $count) {
                    $count = $saved;
                    $floored = true;
                }

                $definition = $definitions->get($metricKey);

                throw_unless($definition instanceof MetricDefinitionData, RuntimeException::class, 'Activity metric definition is missing.');

                $samples[] = new MetricSampleData(
                    identity: $definition->identity,
                    definitionHash: $definition->semanticHash(),
                    day: $day,
                    scope: $scope,
                    representation: $definition->representation,
                    value: MetricValueData::integer($count),
                );
                $checksum[] = [$metricKey, $scope->key(), $count];
            }

            $range = ActivityBucket::query()
                ->where('site_id', $siteId)
                ->where('language', $scope->language)
                ->where('bucket_started_at', '>=', $start->utc())
                ->where('bucket_started_at', '<', $end->utc())
                ->toBase()
                ->selectRaw('MIN(bucket_started_at) AS earliest, MAX(bucket_started_at) AS latest')
                ->first();
            $earliest = data_get($range, 'earliest');
            $latest = data_get($range, 'latest');

            if ($earliest !== null && $latest !== null) {
                $minBucket = $minBucket === null ? (string) $earliest : min($minBucket, (string) $earliest);
                $maxBucket = max((string) $maxBucket, (string) $latest);
            }
        }

        return new MetricCollectionResultData(
            status: MetricCollectionStatus::Complete,
            day: $day,
            coveredScopes: $scopes,
            samples: $samples,
            // The earliest bucket lets a later recount see that the day's start has been pruned, and
            // a kept saved total marks the day partial.
            sourceWatermark: ActivityRawRetention::bucketWatermark('activity-bucket', $minBucket, $maxBucket, $floored),
            sourceChecksum: hash('sha256', json_encode($checksum, JSON_THROW_ON_ERROR)),
            reason: null,
        );
    }

    private function definition(string $metricKey, string $label): MetricDefinitionData
    {
        return new MetricDefinitionData(
            identity: new MetricIdentityData(self::OWNER_PACKAGE, self::COLLECTOR_KEY, $metricKey),
            representation: new MetricRepresentationData(MetricUnitEnum::Count, MetricValueType::Integer),
            scopeType: MetricScopeType::SiteLanguage,
            semantics: new MetricSemanticsData(
                MetricSemantic::Counter,
                MetricAggregation::Sum,
                MetricGapPolicy::Missing,
                MetricBackfillPolicy::CurrentDayOnly,
            ),
            governance: new MetricGovernanceData(
                MetricSource::Database,
                'activity_buckets',
                MetricSensitivity::Internal,
                MetricVisibility::SiteAdmin,
            ),
            labels: ['en' => $label],
        );
    }

    /**
     * The id of each scope's site, a deleted one included: its buckets are held until they are
     * counted and pruned like any other.
     *
     * @param  list<MetricScopeData>  $scopes
     * @return array<string, int>
     */
    private function siteIds(array $scopes): array
    {
        $uuids = array_values(array_unique(array_map(static fn (MetricScopeData $scope): string => (string) $scope->siteUuid, $scopes)));
        $ids = $uuids === [] ? [] : Site::withTrashed()->whereIn('uuid', $uuids)->pluck('id', 'uuid')->map(static fn (mixed $id): int => (int) $id)->all();

        throw_if(count($ids) !== count($uuids), RuntimeException::class, 'Activity metric site scope could not be resolved.');

        return $ids;
    }
}
