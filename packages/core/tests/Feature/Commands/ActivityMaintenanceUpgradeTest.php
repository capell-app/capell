<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Metrics\StoreMetricCollectionRunAction;
use Capell\Core\Actions\Metrics\StoreMetricDailyRollupAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Data\Metrics\MetricDefinitionData;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Data\Metrics\MetricValueData;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Enums\Metrics\MetricPointState;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\Language;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Core\Support\Metrics\ActivityVisitorsDailyMetricsCollector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

// The activity held when this release is installed was rolled up and pruned by the release
// before it. That release cut the raw buckets at a time of day, so the oldest day held may have
// lost its start, recorded a run's start only once it had read the day, and counted only the
// sites and languages enabled at the time. The first rollup after the upgrade settles all of it
// before any prune removes a row.

function upgradeSettings(bool $collecting = true, int $retentionDays = 7, int $visitorRetentionDays = 30): void
{
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturn($collecting);
    $settings->allows('retentionDays')->andReturn($retentionDays);
    $settings->allows('visitorRetentionDays')->andReturn($visitorRetentionDays);
    app()->instance(ActivitySettingsReader::class, $settings);
}

function upgradeSite(): Site
{
    $language = Language::query()->where('code', 'en')->first() ?? Language::factory()->createOne(['code' => 'en']);

    return Site::factory()->createOne(['language_id' => $language->getKey()]);
}

function upgradeViews(Site $site, string $key, string $at, int $times): void
{
    for ($i = 0; $i < $times; $i++) {
        resolve(RecordActivityBucketAction::class)->execute($site, 'en', ActivityBucketSubjectEnum::PageView, $key, CarbonImmutable::parse($at . ' UTC'));
    }
}

function upgradeVisitor(Site $site, string $language, string $day, string $hash): void
{
    ActivityVisitor::query()->create(['site_id' => $site->getKey(), 'language' => $language, 'day' => $day, 'visitor_hash' => str_repeat($hash, 32), 'first_seen_at' => CarbonImmutable::parse($day . ' 09:00:00 UTC')]);
}

/**
 * A rollup as the release before this one stored it: its counts, and a run with the watermark it
 * wrote and the start it recorded once it had read the day.
 *
 * @param  list<array{0: string, 1: MetricScopeData, 2: int}>  $samples
 */
function legacyRollup(string $collectorKey, string $day, string $startedAt, string $watermark, array $samples): void
{
    $collector = $collectorKey === ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY
        ? resolve(ActivityVisitorsDailyMetricsCollector::class)
        : resolve(ActivityBucketsDailyMetricsCollector::class);
    $definitions = collect($collector->definitions())->keyBy(static fn (MetricDefinitionData $definition): string => $definition->identity->metricKey);
    $storeRun = resolve(StoreMetricCollectionRunAction::class);
    $at = CarbonImmutable::parse($startedAt . ' UTC');
    $run = $storeRun->execute($day, 'capell-app/core', $collectorKey, str_repeat('a', 64), MetricCollectionRunStatus::Started, $at);

    foreach ($samples as [$metricKey, $scope, $value]) {
        resolve(StoreMetricDailyRollupAction::class)->execute($run, $definitions[$metricKey], $day, $scope, $value === 0 ? MetricPointState::Zero : MetricPointState::Present, MetricValueData::integer($value));
    }

    $storeRun->execute($day, 'capell-app/core', $collectorKey, str_repeat('a', 64), MetricCollectionRunStatus::Completed, $at, $at, $watermark, hash('sha256', $watermark), null, $run);
}

function storedValue(string $day, string $metricKey, Site $site, ?string $language): ?int
{
    $value = MetricDailyRollup::query()
        ->whereDate('day', $day)
        ->where('metric_key', $metricKey)
        ->where('site_uuid', $site->uuid)
        ->when($language === null, static fn ($query) => $query->whereNull('language'), static fn ($query) => $query->where('language', $language))
        ->value('value');

    return $value === null ? null : (int) $value;
}

/**
 * The day the previous release's prune cut through: five views before its 00:40 cut were removed
 * and three after it are held, and a rollup run by hand at noon, before the day was over, saved
 * all eight. The day after it is held whole.
 */
function cutThroughOldestDay(): array
{
    $site = upgradeSite();
    $page = (string) PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($site->language)->site($site)->createOne()->getKey();
    $scope = MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC');

    upgradeViews($site, $page, '2026-11-13 09:00:00', 3);
    upgradeViews($site, $page, '2026-11-14 10:00:00', 5);
    legacyRollup(ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, '2026-11-13', '2026-11-13 12:00:00', 'activity-bucket:2026-11-13 09:00:00', [['page_views', $scope, 8], ['searches', $scope, 0], ['clicks', $scope, 0]]);
    legacyRollup(ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, '2026-11-14', '2026-11-15 00:25:30', 'activity-bucket:2026-11-14 10:00:00', [['page_views', $scope, 5], ['searches', $scope, 0], ['clicks', $scope, 0]]);

    return [$site, $page];
}

it('settles the oldest held day the previous prune cut through, keeping its saved totals, so the bucket prune is not blocked', function (): void {
    upgradeSettings(retentionDays: 7);
    [$site] = cutThroughOldestDay();

    CarbonImmutable::setTestNow('2026-11-21 00:25:00 UTC');
    $rollup = Artisan::call('capell:activity:rollup');
    CarbonImmutable::setTestNow('2026-11-21 00:40:00 UTC');
    $prune = Artisan::call('capell:activity:prune');

    expect(['rollup' => $rollup, 'prune' => $prune])->toBe(['rollup' => 0, 'prune' => 0])
        ->and(ActivityBucket::query()->whereDate('bucket_started_at', '2026-11-13')->count())->toBe(0)
        // Recounting what is left would have saved three.
        ->and(storedValue('2026-11-13', 'page_views', $site, 'en'))->toBe(8)
        ->and(storedValue('2026-11-14', 'page_views', $site, 'en'))->toBe(5);
});

it('trends no page against the oldest held day the previous prune cut through, as its page counts are only its tail', function (): void {
    upgradeSettings(retentionDays: 7);
    [$site] = cutThroughOldestDay();

    CarbonImmutable::setTestNow('2026-11-21 00:25:00 UTC');
    artisanCommand('capell:activity:rollup');

    // The page had eight views on the 13th and five on the 14th, so it did not gain, though the
    // three held of the 13th would say it did.
    expect(resolve(ReadActivityRangeAction::class)->execute(
        [(int) $site->getKey()],
        'en',
        CarbonImmutable::parse('2026-11-14 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-14 00:00:00 UTC'),
        10,
    )->trendingPages)->toBe([]);
});

it('counts the held views of a site the previous rollup of the oldest held day left out, so they are not pruned uncounted', function (): void {
    upgradeSettings(retentionDays: 7);
    $counted = upgradeSite();
    $switchedOff = upgradeSite();
    $scope = MetricScopeData::siteLanguage($counted->uuid, 'en', 'UTC');

    // The previous release counted only the sites switched on, and its prune cut the 13th at a
    // time of day, so the oldest held day starts after midnight.
    upgradeViews($counted, '41', '2026-11-13 09:00:00', 3);
    upgradeViews($switchedOff, '42', '2026-11-13 10:00:00', 4);
    legacyRollup(ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, '2026-11-13', '2026-11-14 00:25:30', 'activity-bucket:2026-11-13 09:00:00', [['page_views', $scope, 3], ['searches', $scope, 0], ['clicks', $scope, 0]]);

    CarbonImmutable::setTestNow('2026-11-21 00:25:00 UTC');
    artisanCommand('capell:activity:rollup');
    CarbonImmutable::setTestNow('2026-11-21 00:40:00 UTC');
    artisanCommand('capell:activity:prune');

    expect(ActivityBucket::query()->whereDate('bucket_started_at', '2026-11-13')->count())->toBe(0)
        ->and(storedValue('2026-11-13', 'page_views', $counted, 'en'))->toBe(3)
        ->and(storedValue('2026-11-13', 'page_views', $switchedOff, 'en'))->toBe(4);
});

it('counts the views that arrived after a rollup run before the oldest held day was over, so they are not pruned uncounted', function (): void {
    upgradeSettings(retentionDays: 7);
    $site = upgradeSite();
    $scope = MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC');

    // A rollup run by hand at noon saved three views, four more arrived at 15:00, and no nightly
    // rollup ran before the upgrade.
    upgradeViews($site, '42', '2026-11-13 09:00:00', 3);
    legacyRollup(ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, '2026-11-13', '2026-11-13 12:00:00', 'activity-bucket:2026-11-13 09:00:00', [['page_views', $scope, 3], ['searches', $scope, 0], ['clicks', $scope, 0]]);
    upgradeViews($site, '42', '2026-11-13 15:00:00', 4);

    CarbonImmutable::setTestNow('2026-11-21 00:25:00 UTC');
    artisanCommand('capell:activity:rollup');
    CarbonImmutable::setTestNow('2026-11-21 00:40:00 UTC');
    artisanCommand('capell:activity:prune');

    expect(ActivityBucket::query()->whereDate('bucket_started_at', '2026-11-13')->count())->toBe(0)
        ->and(storedValue('2026-11-13', 'page_views', $site, 'en'))->toBe(7);
});

it('counts again a day whose previous rollup recorded its start only after reading it, so views after the read are not pruned uncounted', function (): void {
    upgradeSettings(retentionDays: 1);
    $site = upgradeSite();
    $scope = MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC');

    // A rollup run by hand read the 20th at 23:59, when it held three views, and reached its
    // write after midnight, so the start it recorded is on the 21st. The day is held from its
    // first bucket, so no earlier prune cut through it.
    upgradeViews($site, '42', '2026-11-20 00:01:00', 3);
    legacyRollup(ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, '2026-11-20', '2026-11-21 00:00:05', 'activity-bucket:2026-11-20 00:00:00', [['page_views', $scope, 3], ['searches', $scope, 0], ['clicks', $scope, 0]]);
    upgradeViews($site, '42', '2026-11-20 23:59:00', 2);

    CarbonImmutable::setTestNow('2026-11-22 00:25:00 UTC');
    artisanCommand('capell:activity:rollup');
    CarbonImmutable::setTestNow('2026-11-22 00:40:00 UTC');
    artisanCommand('capell:activity:prune');

    expect(ActivityBucket::query()->whereDate('bucket_started_at', '2026-11-20')->count())->toBe(0)
        ->and(storedValue('2026-11-20', 'page_views', $site, 'en'))->toBe(5);
});

it('keeps the visitor counts of a site switched off and of a language no longer configured through the upgrade and the prune', function (): void {
    upgradeSettings(visitorRetentionDays: 14);
    $kept = upgradeSite();
    $paused = upgradeSite();

    upgradeVisitor($kept, 'en', '2026-11-10', 'a');
    // The paused site had two English readers, and one who read German, a language it no longer
    // offers.
    upgradeVisitor($paused, 'en', '2026-11-10', 'b');
    upgradeVisitor($paused, 'en', '2026-11-10', 'c');
    upgradeVisitor($paused, 'de', '2026-11-10', 'b');

    foreach ([[$kept, 'en', 1], [$paused, 'en', 2], [$paused, 'de', 1]] as [$site, $language, $count]) {
        legacyRollup(ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY, '2026-11-10', '2026-11-11 00:25:30', 'activity-visitor:2026-11-10 09:00:00', [['unique_visitors', MetricScopeData::siteLanguage($site->uuid, $language, 'UTC'), $count]]);
    }

    $paused->forceFill(['status' => false])->save();

    CarbonImmutable::setTestNow('2026-11-25 00:25:00 UTC');
    artisanCommand('capell:activity:rollup');
    CarbonImmutable::setTestNow('2026-11-25 00:45:00 UTC');
    artisanCommand('capell:activity:prune-visitors');

    $visitorDays = static fn (Site $site, ?string $language): int => resolve(ReadActivityRangeAction::class)->visitorDays(
        [(int) $site->getKey()],
        $language,
        CarbonImmutable::parse('2026-11-10 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-10 00:00:00 UTC'),
    );

    expect(ActivityVisitor::query()->count())->toBe(0)
        ->and($visitorDays($kept, null))->toBe(1)
        ->and($visitorDays($paused, 'en'))->toBe(2)
        ->and($visitorDays($paused, 'de'))->toBe(1)
        // Reader b read both languages, so the site had two readers that day.
        ->and($visitorDays($paused, null))->toBe(2);
});

it('settles the held days while collection is paused and every site is switched off, so the prunes can run again', function (): void {
    upgradeSettings(collecting: false, retentionDays: 1, visitorRetentionDays: 14);
    $site = upgradeSite();
    $scope = MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC');

    upgradeVisitor($site, 'en', '2026-11-10', 'a');
    legacyRollup(ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY, '2026-11-10', '2026-11-11 00:25:30', 'activity-visitor:2026-11-10 09:00:00', [['unique_visitors', $scope, 1]]);
    upgradeViews($site, '42', '2026-11-20 08:00:00', 3);
    legacyRollup(ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, '2026-11-20', '2026-11-21 00:25:30', 'activity-bucket:2026-11-20 08:00:00', [['page_views', $scope, 3], ['searches', $scope, 0], ['clicks', $scope, 0]]);
    $site->forceFill(['status' => false])->save();

    CarbonImmutable::setTestNow('2026-11-25 00:25:00 UTC');
    $rollup = Artisan::call('capell:activity:rollup');
    CarbonImmutable::setTestNow('2026-11-25 00:40:00 UTC');
    $prune = Artisan::call('capell:activity:prune');
    $pruneVisitors = Artisan::call('capell:activity:prune-visitors');

    expect(['rollup' => $rollup, 'prune' => $prune, 'visitors' => $pruneVisitors])->toBe(['rollup' => 0, 'prune' => 0, 'visitors' => 0])
        ->and(ActivityBucket::query()->count() + ActivityVisitor::query()->count())->toBe(0)
        ->and(storedValue('2026-11-20', 'page_views', $site, 'en'))->toBe(3)
        ->and(storedValue('2026-11-10', 'site_unique_visitors', $site, null))->toBe(1);
});

it('refuses every prune until the first rollup after the upgrade has settled the held days', function (): void {
    upgradeSettings(retentionDays: 1, visitorRetentionDays: 14);
    $site = upgradeSite();
    $scope = MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC');
    legacyRollup(ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, '2025-01-10', '2025-01-11 00:25:30', 'activity-bucket:empty', [['page_views', $scope, 0], ['searches', $scope, 0], ['clicks', $scope, 0]]);

    CarbonImmutable::setTestNow('2026-11-25 00:50:00 UTC');

    artisanCommand('capell:metrics:prune')
        ->expectsOutputToContain('capell:activity:rollup')
        ->assertFailed();

    expect(MetricCollectionRun::query()->whereDate('day', '2025-01-10')->exists())->toBeTrue();

    artisanCommand('capell:activity:rollup')->assertSuccessful();
    artisanCommand('capell:metrics:prune')->assertSuccessful();

    expect(MetricCollectionRun::query()->whereDate('day', '2025-01-10')->exists())->toBeFalse();
});

it('reads the visitors of a held day past the retention from its markers, not by adding its languages', function (): void {
    upgradeSettings(visitorRetentionDays: 14);
    $site = upgradeSite();

    // Reader a read English and French, reader b only French; the rollup before this release
    // kept only a count per language.
    upgradeVisitor($site, 'en', '2026-11-10', 'a');
    upgradeVisitor($site, 'fr', '2026-11-10', 'a');
    upgradeVisitor($site, 'fr', '2026-11-10', 'b');

    foreach (['en' => 1, 'fr' => 2] as $language => $count) {
        legacyRollup(ActivityVisitorsDailyMetricsCollector::COLLECTOR_KEY, '2026-11-10', '2026-11-11 00:25:30', 'activity-visitor:2026-11-10 09:00:00', [['unique_visitors', MetricScopeData::siteLanguage($site->uuid, $language, 'UTC'), $count]]);
    }

    // Fifteen days on, before the night's rollup and prune.
    CarbonImmutable::setTestNow('2026-11-25 00:10:00 UTC');

    expect(resolve(ReadActivityRangeAction::class)->visitorDays(
        [(int) $site->getKey()],
        null,
        CarbonImmutable::parse('2026-11-10 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-10 00:00:00 UTC'),
    ))->toBe(2);
});

it('does not count again a held visitor day whose daily counts the shorter rollup retention has removed', function (): void {
    upgradeSettings(visitorRetentionDays: 120);
    config()->set('capell.analytics.daily_rollup_retention_days', 30);
    $site = upgradeSite();
    upgradeVisitor($site, 'en', '2026-09-01', 'a');

    CarbonImmutable::setTestNow('2026-09-02 00:25:00 UTC');
    artisanCommand('capell:activity:rollup')->assertSuccessful();

    CarbonImmutable::setTestNow('2026-11-25 00:50:00 UTC');
    artisanCommand('capell:metrics:prune')->assertSuccessful();
    CarbonImmutable::setTestNow('2026-11-26 00:25:00 UTC');
    artisanCommand('capell:activity:rollup')->assertSuccessful();

    // The markers are still held, so the day is read from them, and nothing is rolled up again
    // for the prune to remove the next night.
    expect(MetricCollectionRun::query()->whereDate('day', '2026-09-01')->exists())->toBeFalse()
        ->and(resolve(ReadActivityRangeAction::class)->visitorDays(
            [(int) $site->getKey()],
            null,
            CarbonImmutable::parse('2026-09-01 00:00:00 UTC'),
            CarbonImmutable::parse('2026-09-01 00:00:00 UTC'),
        ))->toBe(1);
});
