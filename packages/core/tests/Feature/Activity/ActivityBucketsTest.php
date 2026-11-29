<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\PruneActivityBucketsAction;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RecordSearchActivityAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Actions\Metrics\RollupDailyMetricsAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Metrics\MetricCollectionStatus;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Capell\Core\Support\Activity\DefaultActivitySettingsReader;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

it('floors activity writes to canonical UTC five-minute buckets and increments atomically', function (): void {
    $site = Site::factory()->createOne();
    $action = resolve(RecordActivityBucketAction::class);

    $action->execute($site, 'en', ActivityBucketSubjectEnum::PageView, '42', CarbonImmutable::parse('2026-08-06 12:04:59 Europe/London'));
    $action->execute($site, 'en', ActivityBucketSubjectEnum::PageView, '42', CarbonImmutable::parse('2026-08-06 12:04:01 Europe/London'));

    $bucket = ActivityBucket::query()->sole();

    expect($bucket->bucket_started_at->toIso8601String())->toBe('2026-08-06T11:00:00+00:00')
        ->and($bucket->count)->toBe(2)
        ->and($bucket->subject_type)->toBe(ActivityBucketSubjectEnum::PageView);
});

it('normalizes search terms and rejects obvious sensitive values', function (): void {
    expect(RecordSearchActivityAction::normalize('  Capell   CMS '))->toBe('capell cms')
        ->and(RecordSearchActivityAction::normalize('person@example.com'))->toBeNull()
        ->and(RecordSearchActivityAction::normalize('https://example.com/search'))->toBeNull()
        ->and(RecordSearchActivityAction::normalize('+44 20 1234 5678'))->toBeNull();
});

it('keeps search collection disabled by default and stores no visitor identifiers', function (): void {
    $site = Site::factory()->createOne();
    $settings = new DefaultActivitySettingsReader;
    app()->instance(ActivitySettingsReader::class, $settings);
    config(['capell.analytics.search_collection_enabled' => false]);

    expect(resolve(RecordSearchActivityAction::class)->execute($site, 'en', 'pricing'))->toBeFalse()
        ->and(ActivityBucket::query()->count())->toBe(0)
        ->and(Schema::getColumnListing('activity_buckets'))
        ->not->toContain('ip')
        ->not->toContain('cookie')
        ->not->toContain('session_id')
        ->not->toContain('user_id')
        ->not->toContain('user_agent');
});

it('registers and protects activity storage', function (): void {
    expect(Schema::hasColumns('activity_buckets', [
        'site_id', 'language', 'subject_type', 'subject_key', 'bucket_started_at', 'count',
    ]))->toBeTrue()
        ->and(CapellCore::getMigrations())->toContain('2026_08_06_000002_create_activity_buckets_table')
        ->and(CapellCore::getProtectedTables())->toContain('activity_buckets');
});

it('rolls activity buckets into daily metric points before retention pruning', function (): void {
    $site = Site::factory()->createOne();
    // The activity held from before this release is settled, as it is after the first rollup.
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    $day = CarbonImmutable::now('UTC')->subDays(2)->toDateString();
    $occurredAt = CarbonImmutable::parse($day . ' 12:04:00 UTC');
    resolve(RecordActivityBucketAction::class)->execute($site, 'en', ActivityBucketSubjectEnum::PageView, '42', $occurredAt);
    resolve(RecordActivityBucketAction::class)->execute($site, 'en', ActivityBucketSubjectEnum::SearchTerm, 'pricing', $occurredAt);
    resolve(RecordActivityBucketAction::class)->execute($site, 'en', ActivityBucketSubjectEnum::Click, '42 /pricing', $occurredAt);

    resolve(MetricCollectorRegistry::class)->register(ActivityBucketsDailyMetricsCollector::class);

    $scope = MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC');

    expect(resolve(RollupDailyMetricsAction::class)->execute($day, [$scope]))->toBe(3)
        ->and(MetricDailyRollup::query()->whereDate('day', $day)->count())->toBe(3)
        ->and(MetricCollectionRun::query()->whereDate('day', $day)->where('status', 'completed')->exists())->toBeTrue();

    expect(fn (): int => resolve(PruneActivityBucketsAction::class)->execute(days: 1))
        ->toThrow(RuntimeException::class)
        ->and(ActivityBucket::query()->count())->toBe(3);

    resolve(RollupActivitySubjectDaysAction::class)->execute($day);

    expect(resolve(PruneActivityBucketsAction::class)->execute(days: 1))->toBe(3)
        ->and(ActivityBucket::query()->count())->toBe(0)
        ->and(ActivitySubjectDay::query()->orderBy('subject_type')->get()->map(
            fn (ActivitySubjectDay $row): array => [$row->subject_type->value, $row->subject_key, $row->count],
        )->all())->toEqualCanonicalizing([
            [ActivityBucketSubjectEnum::PageView->value, '42', 1],
            [ActivityBucketSubjectEnum::Click->value, '42 /pricing', 1],
        ]);
});

// A completed run lets the prune remove the day's buckets, so a run that leaves out a language the
// day holds would remove that language's buckets uncounted.
it('fails a bucket day asked for without a site and language pair it holds', function (): void {
    $site = Site::factory()->createOne();
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    $day = CarbonImmutable::now('UTC')->subDays(2)->toDateString();
    $occurredAt = CarbonImmutable::parse($day . ' 12:04:00 UTC');
    resolve(RecordActivityBucketAction::class)->execute($site, 'en', ActivityBucketSubjectEnum::PageView, '42', $occurredAt);
    resolve(RecordActivityBucketAction::class)->execute($site, 'fr', ActivityBucketSubjectEnum::PageView, '42', $occurredAt);

    $result = resolve(ActivityBucketsDailyMetricsCollector::class)->collect($day, [MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC')]);

    expect($result->status)->toBe(MetricCollectionStatus::Failed)
        ->and($result->samples)->toBe([])
        ->and($result->reason)->toContain('activity buckets for 1 site and language pair');
});

it('does not prune expired buckets when their daily rollup failed', function (): void {
    $site = Site::factory()->createOne();
    resolve(RecordActivityBucketAction::class)->execute(
        $site,
        'en',
        ActivityBucketSubjectEnum::PageView,
        '42',
        CarbonImmutable::now('UTC')->subDays(2),
    );

    expect(fn (): int => resolve(PruneActivityBucketsAction::class)->execute(days: 1))
        ->toThrow(RuntimeException::class)
        ->and(ActivityBucket::query()->count())->toBe(1);
});

it('stamps a bucket row with its bucket start, never the moment of a visit', function (): void {
    CarbonImmutable::setTestNow('2026-08-06 11:03:27 UTC');
    $site = Site::factory()->createOne();
    $action = resolve(RecordActivityBucketAction::class);

    $action->execute($site, 'en', ActivityBucketSubjectEnum::PageView, '42');
    CarbonImmutable::setTestNow('2026-08-06 11:04:51 UTC');
    $action->execute($site, 'en', ActivityBucketSubjectEnum::PageView, '42');

    $bucket = ActivityBucket::query()->sole();

    expect($bucket->count)->toBe(2)
        ->and($bucket->created_at?->toIso8601String())->toBe('2026-08-06T11:00:00+00:00')
        ->and($bucket->updated_at?->toIso8601String())->toBe('2026-08-06T11:00:00+00:00');
});
