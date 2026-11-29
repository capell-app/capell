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

        $definitions = collect($this->definitions())->keyBy(
            static fn (MetricDefinitionData $definition): string => $definition->scopeType->value,
        );
        $samples = [];
        $checksum = [];
        $maxSeenAt = null;

        foreach ($scopes as $scope) {
            $start = CarbonImmutable::parse($day . ' ' . $scope->dayStartsAt, $scope->timezone);
            $end = $start->addDay();
            $siteId = $this->siteId($scope);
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

    private function siteId(MetricScopeData $scope): int
    {
        $siteId = Site::query()
            ->where('uuid', $scope->siteUuid)
            ->value('id');

        throw_unless(is_int($siteId), RuntimeException::class, 'Activity visitor metric site scope could not be resolved.');

        return $siteId;
    }
}
