<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\PruneActivityBucketsAction;
use Capell\Core\Actions\Activity\PruneActivityVisitorsAction;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RecordActivityVisitorAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\Language;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Capell\Core\Support\Metrics\ActivityVisitorsDailyMetricsCollector;
use Carbon\CarbonImmutable;

it('rolls up only the activity already recorded while collection is paused', function (): void {
    CarbonImmutable::setTestNow('2026-08-13 04:00:00 UTC');
    $site = Site::factory()->withTranslations()->create();
    $quietSite = Site::factory()->withTranslations()->create();
    resolve(RecordActivityBucketAction::class)->execute($site, $site->language->code, ActivityBucketSubjectEnum::PageView, '42', CarbonImmutable::parse('2026-08-12 10:00:00 UTC'));

    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnFalse();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(30);

    app()->instance(ActivitySettingsReader::class, $settings);

    artisanCommand('capell:activity:rollup')
        ->expectsOutputToContain('Activity collection is paused')
        ->assertSuccessful();

    $pageViews = MetricDailyRollup::query()->where('metric_key', 'page_views')->where('site_uuid', $site->uuid)->whereDate('day', '2026-08-12')->sole();

    expect((int) $pageViews->value)->toBe(1)
        ->and(MetricDailyRollup::query()->where('site_uuid', $quietSite->uuid)->exists())->toBeFalse();
});

it('settles the upgrade on an install with no site and no activity held, so the prunes can run', function (): void {
    CarbonImmutable::setTestNow('2026-08-13 04:00:00 UTC');
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(30);

    app()->instance(ActivitySettingsReader::class, $settings);

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    expect(resolve(ActivityMaintenanceUpgrade::class)->isComplete())->toBeTrue();

    artisanCommand('capell:activity:prune')->assertSuccessful();
    artisanCommand('capell:activity:prune-visitors')->assertSuccessful();
    artisanCommand('capell:metrics:prune')->assertSuccessful();
});

it('rolls up page views and visitors for every language of enabled sites', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $second = Language::factory()->create();
    SiteDomain::factory()->language($second)->create(['site_id' => $site->id]);
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(30);

    app()->instance(ActivitySettingsReader::class, $settings);

    artisanCommand('capell:activity:rollup', ['--day' => '2026-08-12'])->assertSuccessful();

    $rollups = MetricDailyRollup::query()->where('site_uuid', $site->uuid)->whereDate('day', '2026-08-12')->get();

    foreach (['page_views', 'unique_visitors'] as $metric) {
        expect($rollups->where('metric_key', $metric)->pluck('language')->all())
            ->toEqualCanonicalizing([$site->language->code, $second->code]);
    }

    // The visitor collector also keeps a site-wide count, which has no language.
    expect($rollups->where('metric_key', 'site_unique_visitors')->pluck('language')->all())->toBe([null]);
});

it('uses the previous UTC day when no rollup day is supplied', function (): void {
    CarbonImmutable::setTestNow('2026-08-13 04:00:00 UTC');
    Site::factory()->create();
    // The activity held from before this release is settled, so only the night's day is rolled up.
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(30);

    app()->instance(ActivitySettingsReader::class, $settings);

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    expect(MetricCollectionRun::query()
        ->whereDate('day', '2026-08-12')
        ->where('status', MetricCollectionRunStatus::Completed)
        ->exists())->toBeTrue()
        ->and(MetricCollectionRun::query()->whereDate('day', '!=', '2026-08-12')->exists())->toBeFalse();
});

it('returns failure when the rollup action throws', function (): void {
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(30);

    app()->instance(ActivitySettingsReader::class, $settings);

    artisanCommand('capell:activity:rollup', ['--day' => 'not-a-date'])->assertFailed();
});

it('refuses to roll up a day again once the prune has removed its buckets, keeps its totals and says why', function (): void {
    CarbonImmutable::setTestNow('2026-11-11 00:25:00 UTC');
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(30);
    app()->instance(ActivitySettingsReader::class, $settings);
    $site = Site::factory()->withTranslations()->create();
    $language = $site->language->code;

    foreach (['2026-11-10 01:00:00' => 5, '2026-11-10 20:00:00' => 2] as $at => $views) {
        for ($i = 0; $i < $views; $i++) {
            resolve(RecordActivityBucketAction::class)->execute($site, $language, ActivityBucketSubjectEnum::PageView, '42', CarbonImmutable::parse($at . ' UTC'));
        }
    }

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    // The next night the one-day retention removes the whole day.
    CarbonImmutable::setTestNow('2026-11-12 00:40:00 UTC');
    resolve(PruneActivityBucketsAction::class)->execute();

    expect(ActivityBucket::query()->count())->toBe(0);

    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-10'])
        ->expectsOutputToContain('2026-11-10 activity: Not rolled up again, because the day is older than the 1-day retention of the raw activity buckets')
        ->expectsOutputToContain('2026-11-10 activity-subjects: Not rolled up again')
        ->assertFailed();

    expect(MetricDailyRollup::query()
        ->whereDate('day', '2026-11-10')
        ->where('metric_key', 'page_views')
        ->where('language', $language)
        ->sole()
        ->value)->toEqual(7)
        ->and((int) ActivitySubjectDay::query()->where('day', '2026-11-10')->sum('count'))->toBe(7);
});

/**
 * A site with page views on the 19th: three at 00:10 and two at 12:00, rolled up at 00:25 on the
 * 20th with a one-day retention.
 *
 * @return array{Site, string}
 */
function rolledUpDayWithEarlyViews(): array
{
    CarbonImmutable::setTestNow('2026-11-20 00:25:00 UTC');
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(30);
    app()->instance(ActivitySettingsReader::class, $settings);
    $site = Site::factory()->withTranslations()->create();
    $language = $site->language->code;

    foreach (['2026-11-19 00:10:00' => 3, '2026-11-19 12:00:00' => 2] as $at => $views) {
        for ($i = 0; $i < $views; $i++) {
            resolve(RecordActivityBucketAction::class)->execute($site, $language, ActivityBucketSubjectEnum::PageView, '42', CarbonImmutable::parse($at . ' UTC'));
        }
    }

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    return [$site, $language];
}

function storedPageViews(string $language): mixed
{
    return MetricDailyRollup::query()->whereDate('day', '2026-11-19')->where('metric_key', 'page_views')->where('language', $language)->sole()->value;
}

it('keeps the saved totals of a day the prune before the upgrade cut through when it is counted again, and marks it partial', function (): void {
    [, $language] = rolledUpDayWithEarlyViews();
    // The day was rolled up before the earliest bucket was recorded. Then the old prune, which
    // removed buckets up to a time of day, cut through it at 00:40.
    // The release before kept no page counts.
    MetricCollectionRun::query()->whereDate('day', '2026-11-19')->where('collector_key', 'activity')->update(['source_watermark' => 'activity-bucket:2026-11-19 12:00:00']);
    MetricCollectionRun::query()->whereDate('day', '2026-11-19')->where('collector_key', RollupActivitySubjectDaysAction::COLLECTOR_KEY)->delete();
    ActivitySubjectDay::query()->delete();
    ActivityBucket::query()->where('bucket_started_at', '<', CarbonImmutable::parse('2026-11-19 00:40:00 UTC'))->delete();
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');

    // Two views are held, and the rollup saved five, so the five are kept.
    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-19'])->assertSuccessful();

    expect(storedPageViews($language))->toEqual(5)
        ->and(resolve(ActivityMaintenanceUpgrade::class)->cutDays())->toBe(['2026-11-19']);
});

it('refuses to recount a day whose first buckets have gone since it was rolled up, and recounts it while they are held', function (): void {
    [$site, $language] = rolledUpDayWithEarlyViews();
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');

    // While the whole day is held, a recount is a correction, and picks up a late write.
    resolve(RecordActivityBucketAction::class)->execute($site, $language, ActivityBucketSubjectEnum::PageView, '42', CarbonImmutable::parse('2026-11-19 23:00:00 UTC'));
    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-19'])->assertSuccessful();

    expect(storedPageViews($language))->toEqual(6);

    ActivityBucket::query()->where('bucket_started_at', '<', CarbonImmutable::parse('2026-11-19 00:40:00 UTC'))->delete();

    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-19'])
        ->expectsOutputToContain('2026-11-19 activity: Not rolled up again, because raw activity buckets from the start of the day have been pruned')
        ->expectsOutputToContain('2026-11-19 activity-subjects: Not rolled up again, because raw activity buckets from the start of the day have been pruned')
        ->assertFailed();

    expect(storedPageViews($language))->toEqual(6)
        ->and((int) ActivitySubjectDay::query()->where('day', '2026-11-19')->sum('count'))->toBe(6);
});

it('refuses to roll up a day again once the prune has removed its visitor markers, keeps its counts and says why', function (): void {
    CarbonImmutable::setTestNow('2026-11-11 00:25:00 UTC');
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(14);
    app()->instance(ActivitySettingsReader::class, $settings);
    $site = Site::factory()->withTranslations()->create();
    $language = $site->language->code;

    foreach (['203.0.113.7', '203.0.113.8'] as $ip) {
        resolve(RecordActivityVisitorAction::class)->execute($site, $language, $ip, 'Mozilla/5.0', CarbonImmutable::parse('2026-11-10 09:00:00 UTC'));
    }

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    // Fifteen days on, the fourteen-day retention removes the day's markers.
    CarbonImmutable::setTestNow('2026-11-25 00:45:00 UTC');
    resolve(PruneActivityVisitorsAction::class)->execute();

    expect(ActivityVisitor::query()->count())->toBe(0);

    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-10'])
        ->expectsOutputToContain('2026-11-10 activity-visitors: Not rolled up again, because the day is older than the 14-day retention of the raw visitor markers')
        ->assertFailed();

    expect(MetricDailyRollup::query()
        ->whereDate('day', '2026-11-10')
        ->where('metric_key', ActivityVisitorsDailyMetricsCollector::SITE_UNIQUE_VISITORS_METRIC)
        ->sole()
        ->value)->toEqual(2);
});
