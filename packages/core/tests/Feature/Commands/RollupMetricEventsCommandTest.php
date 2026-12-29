<?php

declare(strict_types=1);

use Capell\Core\Actions\Metrics\StoreMetricEventAction;
use Capell\Core\Data\Metrics\MetricDefinitionData;
use Capell\Core\Data\Metrics\MetricGovernanceData;
use Capell\Core\Data\Metrics\MetricIdentityData;
use Capell\Core\Data\Metrics\MetricRepresentationData;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Data\Metrics\MetricSemanticsData;
use Capell\Core\Enums\Metrics\MetricAggregation;
use Capell\Core\Enums\Metrics\MetricBackfillPolicy;
use Capell\Core\Enums\Metrics\MetricGapPolicy;
use Capell\Core\Enums\Metrics\MetricScopeType;
use Capell\Core\Enums\Metrics\MetricSemantic;
use Capell\Core\Enums\Metrics\MetricSensitivity;
use Capell\Core\Enums\Metrics\MetricSource;
use Capell\Core\Enums\Metrics\MetricValueType;
use Capell\Core\Enums\Metrics\MetricVisibility;
use Capell\Core\Enums\MetricUnitEnum;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\MetricEvent;
use Capell\Core\Support\Metrics\MetricEventRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

it('rejects malformed and future metric rollup days', function (string $day): void {
    artisanCommand('capell:metrics:rollup', ['--day' => $day])->assertFailed();
})->with(['2026-2-1', 'not-a-date', '2999-01-01']);

it('processes pending completed UTC days by default', function (): void {
    // In Auckland it is already 22 July, in UTC it is still the 21st.
    CarbonImmutable::setTestNow('2026-07-22 00:10:00 Pacific/Auckland');
    $definition = new MetricDefinitionData(
        identity: new MetricIdentityData('capell-app/core', 'request_events', 'requests'),
        representation: new MetricRepresentationData(MetricUnitEnum::Count, MetricValueType::Integer),
        scopeType: MetricScopeType::Global,
        semantics: new MetricSemanticsData(MetricSemantic::Event, MetricAggregation::Sum, MetricGapPolicy::Missing, MetricBackfillPolicy::Unsupported),
        governance: new MetricGovernanceData(MetricSource::EventStream, 'request.completed', MetricSensitivity::Internal, MetricVisibility::SiteAdmin),
    );
    resolve(MetricEventRegistry::class)->register($definition);

    foreach (['2026-07-19 12:00:00', '2026-07-20 23:59:59', '2026-07-21 00:00:00'] as $occurredAt) {
        resolve(StoreMetricEventAction::class)->execute($definition, 1, 1, MetricScopeData::global('UTC'), CarbonImmutable::parse($occurredAt, 'UTC'));
    }

    artisanCommand('capell:metrics:rollup')->assertSuccessful()->run();

    expect(MetricDailyRollup::query()->orderBy('day')->get()->map(fn (MetricDailyRollup $rollup): string => $rollup->day->toDateString())->all())
        ->toBe(['2026-07-19', '2026-07-20'])
        ->and(MetricEvent::query()->count())->toBe(1);
});

it('schedules metric rollups at 00:20 UTC with overlap and server guards', function (): void {
    $event = collect(resolve(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'capell:metrics:rollup'));

    expect($event)->not->toBeNull()
        ->and($event?->getExpression())->toBe('20 0 * * *')
        ->and($event?->timezone)->toBe('UTC')
        ->and($event?->withoutOverlapping)->toBeTrue()
        ->and($event?->onOneServer)->toBeTrue();
});
