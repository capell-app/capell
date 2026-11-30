<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\FoldRareActivitySourcesAction;
use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Metrics\RollupDailyMetricsAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Capell\Core\Support\Activity\ActivitySource;
use Capell\Core\Support\Metrics\ActivityVisitorsDailyMetricsCollector;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// The rollup, the source fold and the prunes share the raw activity. These run them as the
// scheduler and a person at the console can: one while another is part-way through, a day
// rolled up before it is over, and an upgrade's older visitor rollups.

function maintenanceSettings(int $retentionDays = 7, int $visitorRetentionDays = 14): void
{
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn($retentionDays);
    $settings->allows('visitorRetentionDays')->andReturn($visitorRetentionDays);
    app()->instance(ActivitySettingsReader::class, $settings);
    // A second run gives up at once rather than waiting for the first, which this process holds.
    app()->instance(ActivityMaintenanceLock::class, new ActivityMaintenanceLock(waitSeconds: 0));
}

function maintenanceViews(Site $site, string $at, int $times): void
{
    for ($i = 0; $i < $times; $i++) {
        resolve(RecordActivityBucketAction::class)->execute($site, $site->language->code, ActivityBucketSubjectEnum::PageView, '42', CarbonImmutable::parse($at . ' UTC'));
    }
}

function storedDayViews(Site $site, string $day): array
{
    return [
        'daily total' => (int) MetricDailyRollup::query()->whereDate('day', $day)->where('metric_key', 'page_views')->where('language', $site->language->code)->value('value'),
        'page counts' => (int) ActivitySubjectDay::query()->where('day', $day)->sum('count'),
    ];
}

it('lets no prune run while a rollup is recounting a day, so the recount never counts a day the prune removed', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 00:25:00 UTC');
    maintenanceSettings(retentionDays: 7);
    $site = Site::factory()->withTranslations()->create();
    maintenanceViews($site, '2026-11-18 09:00:00', 5);
    artisanCommand('capell:activity:rollup')->assertSuccessful();
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');

    // Someone shortens the prune to one day by hand just as a recount of the 18th has checked
    // that the day is held, and before it reads the day's buckets.
    $checked = false;
    // Set before the prune starts, so the prune's own transactions do not start it again.
    $pruneStarted = false;
    $pruneExit = null;
    DB::listen(function (QueryExecuted $query) use (&$checked): void {
        $checked = $checked || (str_contains($query->sql, 'metric_collection_runs') && in_array('activity-subjects', $query->bindings, true));
    });
    Event::listen(TransactionBeginning::class, function () use (&$checked, &$pruneStarted, &$pruneExit): void {
        if ($checked && ! $pruneStarted) {
            $pruneStarted = true;
            $pruneExit = Artisan::call('capell:activity:prune', ['--days' => 1]);
        }
    });

    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-18'])->assertSuccessful();

    expect($pruneExit)->toBe(1)
        ->and((int) ActivityBucket::query()->sum('count'))->toBe(5)
        ->and(storedDayViews($site, '2026-11-18'))->toBe(['daily total' => 5, 'page counts' => 5]);
});

it('refuses to roll up a day that is not over, so the prune never takes a later arrival for counted', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 09:00:00 UTC');
    maintenanceSettings(retentionDays: 1);
    $site = Site::factory()->withTranslations()->create();
    maintenanceViews($site, '2026-11-20 08:00:00', 3);

    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-20'])
        ->expectsOutputToContain('2026-11-20 is not over yet')
        ->assertFailed();

    // More visitors come, and the night's rollup is missed.
    maintenanceViews($site, '2026-11-20 18:00:00', 2);
    CarbonImmutable::setTestNow('2026-11-22 00:40:00 UTC');

    artisanCommand('capell:activity:prune')->assertFailed();

    expect((int) ActivityBucket::query()->sum('count'))->toBe(5);

    artisanCommand('capell:activity:rollup')->assertSuccessful();
    artisanCommand('capell:activity:prune')->assertSuccessful();

    expect(storedDayViews($site, '2026-11-20'))->toBe(['daily total' => 5, 'page counts' => 5]);
});

it('treats a rollup made before its day was over as unfinished, so the catch-up recounts the day before the prune takes it', function (): void {
    CarbonImmutable::setTestNow('2026-11-21 00:25:00 UTC');
    maintenanceSettings(retentionDays: 1);
    $site = Site::factory()->withTranslations()->create();
    maintenanceViews($site, '2026-11-20 08:00:00', 3);
    artisanCommand('capell:activity:rollup')->assertSuccessful();
    // As a rollup run by hand at noon on the 20th left it: it began reading before the day was
    // over, and missed what came later.
    MetricCollectionRun::query()->whereDate('day', '2026-11-20')->update(['started_at' => '2026-11-20 12:00:00', 'collection_started_at' => '2026-11-20 12:00:00']);
    maintenanceViews($site, '2026-11-20 18:00:00', 2);
    CarbonImmutable::setTestNow('2026-11-22 00:40:00 UTC');

    artisanCommand('capell:activity:prune')->assertFailed();

    expect((int) ActivityBucket::query()->sum('count'))->toBe(5);

    artisanCommand('capell:activity:rollup')->assertSuccessful();
    artisanCommand('capell:activity:prune')->assertSuccessful();

    expect(storedDayViews($site, '2026-11-20'))->toBe(['daily total' => 5, 'page counts' => 5]);
});

it('prunes a day rolled up the night after it whatever the application timezone', function (): void {
    // Run times are written in UTC; read back in London summer time they would look an hour early.
    $timezone = date_default_timezone_get();
    date_default_timezone_set('Europe/London');

    try {
        CarbonImmutable::setTestNow('2026-07-02 00:25:00 UTC');
        maintenanceSettings(retentionDays: 1);
        $site = Site::factory()->withTranslations()->create();
        maintenanceViews($site, '2026-07-01 09:00:00', 3);
        artisanCommand('capell:activity:rollup')->assertSuccessful();

        CarbonImmutable::setTestNow('2026-07-03 00:40:00 UTC');
        artisanCommand('capell:activity:prune')->assertSuccessful();

        expect(ActivityBucket::query()->count())->toBe(0)
            ->and(storedDayViews($site, '2026-07-01'))->toBe(['daily total' => 3, 'page counts' => 3]);
    } finally {
        date_default_timezone_set($timezone);
    }
});

it('lets no second rollup fold arrival sources while one is folding, so no arrival is counted twice', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 04:00:00 UTC');
    maintenanceSettings();
    $site = Site::factory()->withTranslations()->create();

    foreach (['jane.example.net' => 2, ActivitySource::OTHER => 1] as $key => $count) {
        ActivitySourceDay::query()->create(['site_id' => $site->getKey(), 'language' => 'en', 'day' => '2026-11-19', 'source_type' => ActivitySourceTypeEnum::Referrer, 'source_key' => $key, 'count' => $count]);
    }

    // The scheduled rollup has read the rare names when someone starts another by hand.
    // Set before the second rollup starts, so its own reads do not start a third.
    $secondStarted = false;
    $secondExit = null;
    DB::listen(function (QueryExecuted $query) use (&$secondStarted, &$secondExit): void {
        if (! $secondStarted && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'activity_source_days') && in_array(ActivitySource::OTHER, $query->bindings, true)) {
            $secondStarted = true;
            $secondExit = Artisan::call('capell:activity:rollup');
        }
    });

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    expect($secondExit)->toBe(1)
        ->and(ActivitySourceDay::query()->pluck('count', 'source_key')->all())->toBe([ActivitySource::OTHER => 3]);
});

it('adds to other only the arrivals of the names its own fold removed', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 04:00:00 UTC');
    $site = Site::factory()->withTranslations()->create();

    foreach (['jane.example.net' => 2, 'intranet.example.org' => 1, ActivitySource::OTHER => 1] as $key => $count) {
        ActivitySourceDay::query()->create(['site_id' => $site->getKey(), 'language' => 'en', 'day' => '2026-11-19', 'source_type' => ActivitySourceTypeEnum::Referrer, 'source_key' => $key, 'count' => $count]);
    }

    // Something else takes one of the rare names after the fold has read them.
    $taken = false;
    DB::listen(function (QueryExecuted $query) use (&$taken): void {
        // The fold's read of the rare rows it counts, after any list of the days to fold.
        if (! $taken && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'activity_source_days') && ! str_contains(strtolower($query->sql), 'distinct')) {
            $taken = true;
            ActivitySourceDay::query()->where('source_key', 'jane.example.net')->delete();
        }
    });

    $refusal = null;

    try {
        resolve(FoldRareActivitySourcesAction::class)->execute();
    } catch (RuntimeException $runtimeException) {
        $refusal = $runtimeException->getMessage();
    }

    // Adding the arrivals of a name it did not remove would count them twice.
    expect(ActivitySourceDay::query()->where('source_key', ActivitySource::OTHER)->value('count'))->toBe(1)
        ->and($refusal)->toContain('changed while they were being counted');
});

it('counts the site-wide visitors of an older visitor rollup from its markers before the prune removes them', function (): void {
    CarbonImmutable::setTestNow('2026-11-11 00:25:00 UTC');
    maintenanceSettings(visitorRetentionDays: 14);
    $site = Site::factory()->withTranslations()->create();

    // Visitor a read English and French, visitor b only French.
    foreach ([['en', 'a'], ['fr', 'a'], ['fr', 'b']] as [$language, $hash]) {
        ActivityVisitor::query()->create(['site_id' => $site->getKey(), 'language' => $language, 'day' => '2026-11-10', 'visitor_hash' => str_repeat($hash, 32), 'first_seen_at' => CarbonImmutable::parse('2026-11-10 09:00:00 UTC')]);
    }

    // The visitor rollup as it ran before this release: a count per language, and no site-wide
    // count.
    resolve(MetricCollectorRegistry::class)->register(ActivityVisitorsDailyMetricsCollector::class);
    resolve(RollupDailyMetricsAction::class)->execute(
        day: '2026-11-10',
        scopes: [MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC'), MetricScopeData::siteLanguage($site->uuid, 'fr', 'UTC')],
        collectorKeys: [ActivityVisitorsDailyMetricsCollector::OWNER_PACKAGE . ':' . ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY],
    );
    MetricCollectionRun::query()
        ->where('collector_key', ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY)
        ->whereDate('day', '2026-11-10')
        ->update(['source_watermark' => 'activity-visitor:2026-11-10 09:00:00']);

    // Fifteen days on, the nightly rollup runs, and then the fourteen-day prune.
    CarbonImmutable::setTestNow('2026-11-25 00:25:00 UTC');
    artisanCommand('capell:activity:rollup')->assertSuccessful();
    CarbonImmutable::setTestNow('2026-11-25 00:45:00 UTC');
    artisanCommand('capell:activity:prune-visitors')->assertSuccessful();

    $visitorDays = resolve(ReadActivityRangeAction::class)->visitorDays(
        [(int) $site->getKey()],
        null,
        CarbonImmutable::parse('2026-11-10 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-10 00:00:00 UTC'),
    );

    expect(ActivityVisitor::query()->whereDate('day', '2026-11-10')->count())->toBe(0)
        ->and($visitorDays)->toBe(2);
});

it('rolls up a quiet day again whatever its age, as nothing was recorded on it to lose', function (): void {
    CarbonImmutable::setTestNow('2026-11-11 00:25:00 UTC');
    maintenanceSettings(retentionDays: 1, visitorRetentionDays: 14);
    Site::factory()->withTranslations()->create();
    artisanCommand('capell:activity:rollup')->assertSuccessful();

    // A month on, the 10th is far beyond both retentions.
    CarbonImmutable::setTestNow('2026-12-11 10:00:00 UTC');

    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-10'])->assertSuccessful();

    expect(MetricCollectionRun::query()->whereDate('day', '2026-11-10')->where('status', MetricCollectionRunStatus::Failed)->count())->toBe(0);
});
