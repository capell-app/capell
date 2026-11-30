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
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityRawRetention;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Unique visitors per scope-day.
 *
 * This is deliberately a sibling of ActivityBucketsDailyMetricsCollector rather
 * than another metric on it: that collector's watermark, checksum and prune
 * guard are all derived from activity_buckets, and sourcing a metric from a
 * different table would corrupt those semantics.
 *
 * The daily values must never be summed to answer a "how many people" question.
 * A visitor returning on three days contributes to three daily values but is one
 * person. Summed, they are visitor-days, and are reported only as that.
 *
 * Each site-language scope counts the visitors seen in that language. The site
 * scope counts each visitor once whatever languages they read, because the
 * visitor marker does not depend on the language. A site-wide figure reads the
 * site scope; adding the languages would count a reader of two languages twice.
 */
final class ActivityVisitorsDailyMetricsCollector implements CollectsDailyMetrics
{
    public const string OWNER_PACKAGE = 'capell-app/core';

    public const string COLLECTOR_KEY = 'activity-visitors';

    public const string UNIQUE_VISITORS_METRIC = 'unique_visitors';

    public const string SITE_UNIQUE_VISITORS_METRIC = 'site_unique_visitors';

    /**
     * The watermark of a run that counted the site figure too. A run from before that figure
     * existed has the `activity-visitor` prefix, so the nightly catch-up counts its day again
     * from the markers, and the prune keeps them until it has.
     */
    public const string WATERMARK_PREFIX = 'activity-visitor-site';

    public function __construct(private readonly ActivityRawRetention $retention) {}

    /** @return list<MetricDefinitionData> */
    public function definitions(): array
    {
        return [
            $this->definition(self::UNIQUE_VISITORS_METRIC, MetricScopeType::SiteLanguage, 'Unique visitors observed'),
            $this->definition(self::SITE_UNIQUE_VISITORS_METRIC, MetricScopeType::Site, 'Unique visitors observed across languages'),
        ];
    }

    /**
     * @param  list<MetricScopeData>  $scopes
     */
    public function collect(string $day, array $scopes): MetricCollectionResultData
    {
        // A day that is not over is not counted, and a day whose markers are gone keeps its
        // stored counts: counting what is left would replace them with nothing.
        $refusal = $this->retention->visitorRollupRefusal($day, self::OWNER_PACKAGE, self::COLLECTOR_KEY);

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
        $uncounted = $this->uncounted($day, $scopes, $siteIds);

        if ($uncounted > 0) {
            return new MetricCollectionResultData(
                status: MetricCollectionStatus::Failed,
                day: $day,
                coveredScopes: [],
                samples: [],
                sourceWatermark: null,
                sourceChecksum: null,
                reason: sprintf('%s was not rolled up, because it holds visitor markers for %d site and language pair(s) whose counts were not asked for. Counted without them, the prune would remove their markers uncounted.', $day, $uncounted),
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
                reason: 'No site or site-language scopes were supplied.',
            );
        }

        $definitions = collect($this->definitions())->keyBy(
            static fn (MetricDefinitionData $definition): string => $definition->scopeType->value,
        );
        $samples = [];
        $checksum = [];
        $maxSeenAt = null;

        foreach ($scopes as $scope) {
            $start = CarbonImmutable::parse($day . ' ' . $scope->dayStartsAt, $scope->timezone);
            $end = $start->addDay();
            $siteId = $siteIds[$scope->siteUuid];
            $window = ActivityVisitor::query()
                ->where('site_id', $siteId)
                ->when($scope->type === MetricScopeType::SiteLanguage, fn (Builder $query): Builder => $query->where('language', $scope->language))
                ->where('first_seen_at', '>=', $start->utc())
                ->where('first_seen_at', '<', $end->utc());
            $count = (int) (clone $window)->distinct()->count('visitor_hash');
            $definition = $definitions->get($scope->type->value);

            throw_unless($definition instanceof MetricDefinitionData, RuntimeException::class, 'Activity visitor metric definition is missing for the scope.');

            $samples[] = new MetricSampleData(
                identity: $definition->identity,
                definitionHash: $definition->semanticHash(),
                day: $day,
                scope: $scope,
                representation: $definition->representation,
                value: MetricValueData::integer($count),
            );
            $checksum[] = [$definition->identity->metricKey, $scope->key(), $count];

            $seenAt = (clone $window)->max('first_seen_at');

            if ($seenAt !== null) {
                $maxSeenAt = max((string) $maxSeenAt, (string) $seenAt);
            }
        }

        return new MetricCollectionResultData(
            status: MetricCollectionStatus::Complete,
            day: $day,
            coveredScopes: $scopes,
            samples: $samples,
            sourceWatermark: self::WATERMARK_PREFIX . ':' . ($maxSeenAt ?? 'empty'),
            sourceChecksum: hash('sha256', json_encode($checksum, JSON_THROW_ON_ERROR)),
            reason: null,
        );
    }

    private function definition(string $metricKey, MetricScopeType $scopeType, string $label): MetricDefinitionData
    {
        return new MetricDefinitionData(
            identity: new MetricIdentityData(self::OWNER_PACKAGE, self::COLLECTOR_KEY, $metricKey),
            representation: new MetricRepresentationData(MetricUnitEnum::Count, MetricValueType::Integer),
            scopeType: $scopeType,
            semantics: new MetricSemanticsData(
                // Gauge, not Counter: the framework forbids summing a gauge,
                // which is exactly the guarantee unique visitors need.
                MetricSemantic::Gauge,
                MetricAggregation::Maximum,
                MetricGapPolicy::Missing,
                MetricBackfillPolicy::CurrentDayOnly,
            ),
            governance: new MetricGovernanceData(
                MetricSource::Database,
                'activity_visitors',
                MetricSensitivity::Internal,
                MetricVisibility::SiteAdmin,
            ),
            labels: ['en' => $label],
        );
    }

    /**
     * The site and language pairs holding markers on the day whose language count or site count
     * was not asked for. A completed run is what lets the prune remove the day's markers, so it
     * must count all of them.
     *
     * @param  list<MetricScopeData>  $scopes
     * @param  array<string, int>  $siteIds
     */
    private function uncounted(string $day, array $scopes, array $siteIds): int
    {
        $languages = [];
        $sites = [];

        foreach ($scopes as $scope) {
            $siteId = $siteIds[$scope->siteUuid];

            if ($scope->type === MetricScopeType::SiteLanguage) {
                $languages[$siteId . ':' . $scope->language] = true;
            } else {
                $sites[$siteId] = true;
            }
        }

        return count(array_filter(
            $this->retention->heldVisitorScopes($day),
            static fn (string $pair): bool => ! isset($languages[$pair]) || ! isset($sites[(int) explode(':', $pair, 2)[0]]),
        ));
    }

    /**
     * The id of each scope's site, a deleted one included: its markers are held until they are
     * counted and pruned like any other.
     *
     * @param  list<MetricScopeData>  $scopes
     * @return array<string, int>
     */
    private function siteIds(array $scopes): array
    {
        $uuids = array_values(array_unique(array_map(static fn (MetricScopeData $scope): string => (string) $scope->siteUuid, $scopes)));
        $ids = $uuids === [] ? [] : Site::withTrashed()->whereIn('uuid', $uuids)->pluck('id', 'uuid')->map(static fn (mixed $id): int => (int) $id)->all();

        throw_if(count($ids) !== count($uuids), RuntimeException::class, 'Activity visitor metric site scope could not be resolved.');

        return $ids;
    }
}
