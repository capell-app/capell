<?php

declare(strict_types=1);

use Capell\Core\Actions\Metrics\RollupDailyMetricsAction;
use Capell\Core\Data\Metrics\MetricDefinitionData;
use Capell\Core\Data\Metrics\MetricGovernanceData;
use Capell\Core\Data\Metrics\MetricIdentityData;
use Capell\Core\Data\Metrics\MetricRepresentationData;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Data\Metrics\MetricSemanticsData;
use Capell\Core\Enums\Metrics\MetricAggregation;
use Capell\Core\Enums\Metrics\MetricBackfillPolicy;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Enums\Metrics\MetricGapPolicy;
use Capell\Core\Enums\Metrics\MetricPointState;
use Capell\Core\Enums\Metrics\MetricScopeType;
use Capell\Core\Enums\Metrics\MetricSemantic;
use Capell\Core\Enums\Metrics\MetricSensitivity;
use Capell\Core\Enums\Metrics\MetricSource;
use Capell\Core\Enums\Metrics\MetricValueType;
use Capell\Core\Enums\Metrics\MetricVisibility;
use Capell\Core\Enums\MetricUnitEnum;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Capell\Core\Support\TableName;
use Capell\Core\Tests\Support\RollupTestMetricCollector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

it('atomically stores a complete collector day and replaces an earlier snapshot', function (): void {
    $registry = resolve(MetricCollectorRegistry::class);
    $registry->register(RollupTestMetricCollector::class);

    $scope = MetricScopeData::global('UTC');
    $action = resolve(RollupDailyMetricsAction::class);

    expect($action->execute('2026-07-21', [$scope]))->toBe(1)
        ->and($action->execute('2026-07-21', [$scope]))->toBe(1)
        ->and(MetricDailyRollup::query()->count())->toBe(1);

    $rollup = MetricDailyRollup::query()->sole();

    expect($rollup->value)->toBe('7')
        ->and($rollup->point_state)->toBe(MetricPointState::Present)
        ->and(MetricCollectionRun::query()->where('status', MetricCollectionRunStatus::Completed)->count())->toBe(2);
});

it('keeps the stored values of a scope that a later run of the day does not cover', function (): void {
    resolve(MetricCollectorRegistry::class)->register(RollupTestMetricCollector::class);
    $action = resolve(RollupDailyMetricsAction::class);

    // As a site switched off after the day was first rolled up: the later run counts the other
    // scope only, and must not take the first one's value with it.
    $action->execute('2026-07-21', [MetricScopeData::global('UTC')]);
    $action->execute('2026-07-21', [MetricScopeData::global('Europe/London')]);

    expect(MetricDailyRollup::query()->pluck('scope_key')->sort()->values()->all())->toBe([
        MetricScopeData::global('Europe/London')->key(),
        MetricScopeData::global('UTC')->key(),
    ]);
});

it('records when the collector began reading, so a read begun before the day ended never passes for a whole day', function (): void {
    resolve(MetricCollectorRegistry::class)->register(RollupTestMetricCollector::class);
    CarbonImmutable::setTestNow('2026-07-21 23:59:50 UTC');
    // The read begins before midnight and the write comes after it.
    RollupTestMetricCollector::$whileReading = static fn () => CarbonImmutable::setTestNow('2026-07-22 00:00:10 UTC');

    try {
        resolve(RollupDailyMetricsAction::class)->execute('2026-07-21', [MetricScopeData::global('UTC')]);
    } finally {
        RollupTestMetricCollector::$whileReading = null;
    }

    $run = MetricCollectionRun::query()->sole();

    expect($run->getRawOriginal('collection_started_at'))->toStartWith('2026-07-21 23:59:50')
        ->and($run->getRawOriginal('started_at'))->toStartWith('2026-07-22 00:00:10');
});

function rollupTestDefinition(): MetricDefinitionData
{
    return new MetricDefinitionData(
        identity: new MetricIdentityData('capell-app/test', 'daily', 'requests'),
        representation: new MetricRepresentationData(MetricUnitEnum::Count, MetricValueType::Integer),
        scopeType: MetricScopeType::Global,
        semantics: new MetricSemanticsData(
            MetricSemantic::Counter,
            MetricAggregation::Sum,
            MetricGapPolicy::Missing,
            MetricBackfillPolicy::Supported,
        ),
        governance: new MetricGovernanceData(
            MetricSource::Database,
            'tests.requests',
            MetricSensitivity::Internal,
            MetricVisibility::PlatformOps,
        ),
    );
}

it('adds and drops the collection start column again after an upgrade stopped partway', function (): void {
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_11_29_000030_add_collection_started_at_to_metric_collection_runs_table.php';
    $table = TableName::resolve('metric_collection_runs');

    // On MariaDB and MySQL the column commits on its own, so an upgrade that stops before the
    // migration is recorded leaves the column there for the next upgrade to add again.
    $migration->up();

    expect(Schema::hasColumn($table, 'collection_started_at'))->toBeTrue();

    $migration->down();
    $migration->down();

    expect(Schema::hasColumn($table, 'collection_started_at'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn($table, 'collection_started_at'))->toBeTrue();
});
