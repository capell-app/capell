<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\PruneActivityBucketsAction;
use Capell\Core\Actions\Activity\PruneActivityVisitorsAction;
use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Actions\Metrics\PruneMetricDailyRollupsAction;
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
use Capell\Core\Models\Language;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Capell\Core\Support\Activity\ActivitySource;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Core\Support\Metrics\ActivityVisitorsDailyMetricsCollector;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/** @return array<int, array{string, string, int}> the day's rows as [type, key, count] */
function subjectDayRows(string $day): array
{
    return ActivitySubjectDay::query()
        ->where('day', $day)
        ->orderBy('subject_type')
        ->orderBy('subject_key')
        ->get()
        ->map(static fn (ActivitySubjectDay $row): array => [$row->subject_type->value, $row->subject_key, $row->count])
        ->all();
}

function recordSubject(Site $site, ActivityBucketSubjectEnum $type, string $key, string $at, int $times = 1): void
{
    for ($i = 0; $i < $times; $i++) {
        resolve(RecordActivityBucketAction::class)->execute($site, 'en', $type, $key, CarbonImmutable::parse($at . ' UTC'));
    }
}

function enableActivityCollection(): void
{
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(30);
    app()->instance(ActivitySettingsReader::class, $settings);
}

function storeSubjectBucket(Site $site, string $key, string $at, int $count): void
{
    ActivityBucket::query()->create([
        'site_id' => $site->getKey(),
        'language' => 'en',
        'subject_type' => ActivityBucketSubjectEnum::PageView,
        'subject_key' => $key,
        'bucket_started_at' => CarbonImmutable::parse($at . ' UTC'),
        'count' => $count,
    ]);
}

it('keeps page views and click names for the day, never a search term, and gives the same rows when run again', function (): void {
    // The next night, while the day's buckets are still held.
    CarbonImmutable::setTestNow('2026-11-11 00:30:00 UTC');
    $site = Site::factory()->createOne();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-10 09:01:00', 3);
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-10 17:30:00');
    recordSubject($site, ActivityBucketSubjectEnum::Click, '42 /pricing', '2026-11-10 09:02:00', 2);
    recordSubject($site, ActivityBucketSubjectEnum::SearchTerm, 'jane smith invoice', '2026-11-10 09:03:00');
    // The next day stays out of this one.
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-11 00:00:00');

    $rollup = resolve(RollupActivitySubjectDaysAction::class);
    $rollup->execute('2026-11-10');

    $first = subjectDayRows('2026-11-10');
    $rollup->execute('2026-11-10');

    expect($first)->toBe([
        [ActivityBucketSubjectEnum::Click->value, '42 /pricing', 2],
        [ActivityBucketSubjectEnum::PageView->value, '42', 4],
    ])
        ->and(subjectDayRows('2026-11-10'))->toBe($first)
        ->and(ActivitySubjectDay::query()->count())->toBe(2)
        ->and(MetricCollectionRun::query()
            ->where('collector_key', RollupActivitySubjectDaysAction::COLLECTOR_KEY)
            ->where('status', MetricCollectionRunStatus::Completed)
            ->pluck('source_checksum')
            ->unique()
            ->count())->toBe(1);
});

it('follows the day while its buckets still grow', function (): void {
    // The next night, while the day's buckets are still held.
    CarbonImmutable::setTestNow('2026-11-11 00:30:00 UTC');
    $site = Site::factory()->createOne();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-10 09:01:00');

    $rollup = resolve(RollupActivitySubjectDaysAction::class);
    $rollup->execute('2026-11-10');
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-10 23:59:00');
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '43', '2026-11-10 23:59:00');
    $rollup->execute('2026-11-10');

    expect(subjectDayRows('2026-11-10'))->toBe([
        [ActivityBucketSubjectEnum::PageView->value, '42', 2],
        [ActivityBucketSubjectEnum::PageView->value, '43', 1],
    ]);
});

it('refuses to roll up a day again once the prune has removed its buckets, and keeps its rows', function (): void {
    CarbonImmutable::setTestNow('2026-11-11 00:30:00 UTC');
    enableActivityCollection();
    $site = Site::factory()->createOne();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-10 01:00:00', 5);
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '43', '2026-11-10 20:00:00', 2);
    artisanCommand('capell:activity:rollup')->assertSuccessful();

    // The next night the one-day retention removes the whole day.
    CarbonImmutable::setTestNow('2026-11-12 00:40:00 UTC');
    resolve(PruneActivityBucketsAction::class)->execute();

    expect(ActivityBucket::query()->count())->toBe(0)
        ->and(fn (): int => resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-10'))
        ->toThrow(RuntimeException::class, 'older than the 1-day retention of the raw activity buckets');

    expect(subjectDayRows('2026-11-10'))->toBe([
        [ActivityBucketSubjectEnum::PageView->value, '42', 5],
        [ActivityBucketSubjectEnum::PageView->value, '43', 2],
    ])
        ->and(MetricCollectionRun::query()
            ->where('collector_key', RollupActivitySubjectDaysAction::COLLECTOR_KEY)
            ->latest('id')
            ->first()
            ?->status)->toBe(MetricCollectionRunStatus::Failed);
});

it('refuses to roll up a day again once a shorter prune has removed it, though the retention would keep it', function (): void {
    CarbonImmutable::setTestNow('2026-11-12 00:40:00 UTC');
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(7);
    app()->instance(ActivitySettingsReader::class, $settings);
    $site = Site::factory()->createOne();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-10 09:00:00', 4);
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-11 09:00:00', 1);
    artisanCommand('capell:activity:rollup')->assertSuccessful();

    // Asked for one day once, the prune removes the 10th, which the seven-day setting would keep.
    resolve(PruneActivityBucketsAction::class)->execute(days: 1);

    expect(fn (): int => resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-10'))
        ->toThrow(RuntimeException::class, 'none of the raw activity buckets from the day or earlier are still held')
        ->and(subjectDayRows('2026-11-10'))->toBe([[ActivityBucketSubjectEnum::PageView->value, '42', 4]])
        // A day whose buckets are all held can still be recounted.
        ->and(resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-11'))->toBe(1);
});

it('rolls up a quiet day again, as nothing was recorded on it to lose', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 04:00:00 UTC');
    enableActivityCollection();
    Site::factory()->createOne();

    // No visitor came on the 19th, so no raw activity is held at all.
    artisanCommand('capell:activity:rollup')->assertSuccessful();
    artisanCommand('capell:activity:rollup')->assertSuccessful();

    expect(MetricCollectionRun::query()->whereDate('day', '2026-11-19')->where('status', MetricCollectionRunStatus::Failed)->count())->toBe(0);
});

it('runs only the rollups a held day is missing, so the catch-up never recounts a finished one', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 04:00:00 UTC');
    enableActivityCollection();
    $site = Site::factory()->createOne();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-18 09:00:00', 2);
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-18');

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    $runs = static fn (string $collector): int => MetricCollectionRun::query()
        ->where('collector_key', $collector)
        ->whereDate('day', '2026-11-18')
        ->count();

    expect($runs(RollupActivitySubjectDaysAction::COLLECTOR_KEY))->toBe(1)
        ->and($runs(ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY))->toBeGreaterThanOrEqual(1)
        ->and(MetricCollectionRun::query()
            ->where('collector_key', ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY)
            ->whereDate('day', '2026-11-18')
            ->where('status', MetricCollectionRunStatus::Completed)
            ->exists())->toBeTrue();
});

it('keeps the busiest names a day and counts the rest as other, so the total stays true', function (): void {
    // The next night, while the day's buckets are still held.
    CarbonImmutable::setTestNow('2026-11-11 00:30:00 UTC');
    $site = Site::factory()->createOne();
    $names = RollupActivitySubjectDaysAction::MAX_SUBJECTS_PER_DAY + 5;

    // Page i is viewed i times, so the five quietest pages hold 1 + 2 + 3 + 4 + 5 = 15 views.
    foreach (range(1, $names) as $page) {
        storeSubjectBucket($site, (string) $page, '2026-11-10 09:00:00', $page);
    }

    $rollup = resolve(RollupActivitySubjectDaysAction::class);
    $rollup->execute('2026-11-10');

    $total = (int) ActivityBucket::query()->sum('count');

    expect(ActivitySubjectDay::query()->count())->toBe(RollupActivitySubjectDaysAction::MAX_SUBJECTS_PER_DAY + 1)
        ->and(ActivitySubjectDay::query()->where('subject_key', ActivitySource::OTHER)->value('count'))->toBe(15)
        ->and(ActivitySubjectDay::query()->whereIn('subject_key', ['1', '5'])->exists())->toBeFalse()
        ->and((int) ActivitySubjectDay::query()->sum('count'))->toBe($total);

    // Page 1 becomes the busiest, so page 6 drops into other and its own row goes.
    storeSubjectBucket($site, '1', '2026-11-10 10:00:00', 1000);
    $rollup->execute('2026-11-10');

    expect(ActivitySubjectDay::query()->count())->toBe(RollupActivitySubjectDaysAction::MAX_SUBJECTS_PER_DAY + 1)
        ->and(ActivitySubjectDay::query()->where('subject_key', '1')->value('count'))->toBe(1001)
        ->and(ActivitySubjectDay::query()->where('subject_key', '6')->exists())->toBeFalse()
        ->and(ActivitySubjectDay::query()->where('subject_key', ActivitySource::OTHER)->value('count'))->toBe(2 + 3 + 4 + 5 + 6)
        ->and((int) ActivitySubjectDay::query()->sum('count'))->toBe($total + 1000);
});

it('rolls up every held day still missing a rollup, so an upgrade or a failed night catches up', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 04:00:00 UTC');
    enableActivityCollection();
    $site = Site::factory()->createOne();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-17 09:00:00', 2);
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-19 09:00:00', 3);
    // Today is not over, so it waits for tomorrow night.
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-20 03:00:00');

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    expect(subjectDayRows('2026-11-17'))->toBe([[ActivityBucketSubjectEnum::PageView->value, '42', 2]])
        ->and(subjectDayRows('2026-11-19'))->toBe([[ActivityBucketSubjectEnum::PageView->value, '42', 3]])
        ->and(subjectDayRows('2026-11-20'))->toBe([])
        // Both rollups of the held day are done, so the prune can now remove it.
        ->and(resolve(PruneActivityBucketsAction::class)->execute(days: 1))->toBe(1);
});

it('still rolls up the other days when one day fails, and reports the failure', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 04:00:00 UTC');
    enableActivityCollection();
    $site = Site::factory()->createOne();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-17 09:00:00', 2);
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-19 09:00:00', 3);
    // A deploy whose migration has not run yet: the page and click rollup fails on every day.
    Schema::drop('activity_subject_days');

    artisanCommand('capell:activity:rollup')
        ->expectsOutputToContain('2026-11-17 activity-subjects: ')
        ->expectsOutputToContain('2026-11-19 activity-subjects: ')
        ->assertFailed();

    expect(MetricCollectionRun::query()
        ->where('collector_key', ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY)
        ->where('status', MetricCollectionRunStatus::Completed)
        ->pluck('day')
        ->map->toDateString()
        ->sort()
        ->values()
        ->all())->toBe(['2026-11-17', '2026-11-19']);
});

it('counts a referrer or campaign seen fewer than three times in a closed day as other', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 04:00:00 UTC');
    enableActivityCollection();
    $site = Site::factory()->createOne();

    foreach ([
        ['2026-11-19', ActivitySourceTypeEnum::Referrer, 'news.example.com', 3],
        ['2026-11-19', ActivitySourceTypeEnum::Referrer, 'jane.example.net', 1],
        ['2026-11-19', ActivitySourceTypeEnum::Referrer, 'intranet.example.org', 2],
        ['2026-11-19', ActivitySourceTypeEnum::Referrer, ActivitySource::OTHER, 1],
        ['2026-11-19', ActivitySourceTypeEnum::Campaign, 'newsletter / email / for-jane', 1],
        // Today is still counting, so a name seen once so far stays.
        ['2026-11-20', ActivitySourceTypeEnum::Referrer, 'jane.example.net', 1],
    ] as [$day, $type, $key, $count]) {
        ActivitySourceDay::query()->create([
            'site_id' => $site->getKey(),
            'language' => 'en',
            'day' => $day,
            'source_type' => $type,
            'source_key' => $key,
            'count' => $count,
        ]);
    }

    $sources = static fn (): array => ActivitySourceDay::query()
        ->orderBy('day')
        ->orderBy('source_type')
        ->orderBy('source_key')
        ->get()
        ->map(static fn (ActivitySourceDay $row): array => [$row->day->toDateString(), $row->source_type->value, $row->source_key, $row->count])
        ->all();
    $expected = [
        ['2026-11-19', ActivitySourceTypeEnum::Campaign->value, ActivitySource::OTHER, 1],
        ['2026-11-19', ActivitySourceTypeEnum::Referrer->value, ActivitySource::OTHER, 4],
        ['2026-11-19', ActivitySourceTypeEnum::Referrer->value, 'news.example.com', 3],
        ['2026-11-20', ActivitySourceTypeEnum::Referrer->value, 'jane.example.net', 1],
    ];

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    expect($sources())->toEqualCanonicalizing($expected);

    artisanCommand('capell:activity:rollup')->assertSuccessful();

    expect($sources())->toEqualCanonicalizing($expected);
});

it('reads a range from the daily rows and the raw buckets without counting a day twice', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    $about = (string) PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->createOne()->getKey();
    $offers = (string) PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->createOne()->getKey();
    $otherSite = Site::factory()->createOne();

    // Rolled up, raw buckets still held: read once, from the daily rows.
    recordSubject($site, ActivityBucketSubjectEnum::PageView, $about, '2026-11-18 09:00:00', 4);
    // Not rolled up: read from the raw buckets.
    recordSubject($site, ActivityBucketSubjectEnum::PageView, $offers, '2026-11-20 09:00:00', 3);
    recordSubject($site, ActivityBucketSubjectEnum::Click, $about . ' /pricing', '2026-11-20 09:00:00', 2);
    recordSubject($otherSite, ActivityBucketSubjectEnum::PageView, $about, '2026-11-20 09:00:00', 50);
    // The same browser on two days is two visitor-days, never one person.
    foreach ([['2026-11-18', 'a'], ['2026-11-18', 'b'], ['2026-11-20', 'a']] as [$day, $hash]) {
        ActivityVisitor::query()->create([
            'site_id' => $site->getKey(),
            'language' => 'en',
            'day' => $day,
            'visitor_hash' => str_repeat($hash, 32),
            'first_seen_at' => CarbonImmutable::parse($day . ' 09:00:00 UTC'),
        ]);
    }

    enableActivityCollection();
    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-18'])->assertSuccessful();

    $range = resolve(ReadActivityRangeAction::class)->execute(
        [(int) $site->getKey()],
        'en',
        CarbonImmutable::parse('2026-11-18 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-20 00:00:00 UTC'),
        10,
    );

    expect($range->days)->toBe(3)
        ->and($range->pageViews)->toBe(7)
        ->and($range->clicks)->toBe(2)
        ->and($range->topPages)->toBe([
            ['pageUrlId' => (int) $about, 'count' => 4],
            ['pageUrlId' => (int) $offers, 'count' => 3],
        ])
        ->and($range->topClicks)->toBe([['pageUrlId' => (int) $about, 'name' => '/pricing', 'count' => 2]])
        ->and($range->visitorDays)->toBe(3)
        ->and($range->averageDailyVisitors)->toBe(1.0);
});

it('counts a visitor who read two languages once a day across the site, from the markers and then the rollup', function (): void {
    CarbonImmutable::setTestNow('2026-11-11 00:25:00 UTC');
    enableActivityCollection();
    $site = Site::factory()->createOne();

    // Visitor a read English and French, visitor b only French.
    foreach ([['en', 'a'], ['fr', 'a'], ['fr', 'b']] as [$language, $hash]) {
        ActivityVisitor::query()->create([
            'site_id' => $site->getKey(),
            'language' => $language,
            'day' => '2026-11-10',
            'visitor_hash' => str_repeat($hash, 32),
            'first_seen_at' => CarbonImmutable::parse('2026-11-10 09:00:00 UTC'),
        ]);
    }

    $visitorDays = static fn (?string $language): int => resolve(ReadActivityRangeAction::class)->visitorDays(
        [(int) $site->getKey()],
        $language,
        CarbonImmutable::parse('2026-11-10 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-10 00:00:00 UTC'),
    );

    expect([$visitorDays(null), $visitorDays('en'), $visitorDays('fr')])->toBe([2, 1, 2]);

    resolve(MetricCollectorRegistry::class)->register(ActivityVisitorsDailyMetricsCollector::class);
    resolve(RollupDailyMetricsAction::class)->execute(
        day: '2026-11-10',
        scopes: [
            MetricScopeData::siteLanguage($site->uuid, 'en', 'UTC'),
            MetricScopeData::siteLanguage($site->uuid, 'fr', 'UTC'),
            MetricScopeData::site($site->uuid, 'UTC'),
        ],
    );

    // A month on, the markers are gone and the day is read from its rollup.
    CarbonImmutable::setTestNow('2026-12-11 00:45:00 UTC');
    // The activity held from before this release is settled, as it is after the first rollup.
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    resolve(PruneActivityVisitorsAction::class)->execute();

    expect(ActivityVisitor::query()->count())->toBe(0)
        ->and([$visitorDays(null), $visitorDays('en'), $visitorDays('fr')])->toBe([2, 1, 2]);

    // A day rolled up before the site-wide count existed can only add its languages.
    MetricDailyRollup::query()->where('metric_key', ActivityVisitorsDailyMetricsCollector::SITE_UNIQUE_VISITORS_METRIC)->delete();

    expect($visitorDays(null))->toBe(3);
});

it('shows no trending pages while part of the previous period is unknown', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');
    enableActivityCollection();
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    $about = (string) PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->createOne()->getKey();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, $about, '2026-11-18 09:00:00');
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-18');
    recordSubject($site, ActivityBucketSubjectEnum::PageView, $about, '2026-11-20 09:00:00', 5);

    $trending = static fn (): array => resolve(ReadActivityRangeAction::class)->execute(
        [(int) $site->getKey()],
        'en',
        CarbonImmutable::parse('2026-11-19 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-20 00:00:00 UTC'),
        10,
    )->trendingPages;

    // The 17th, the first day of the previous period, was never rolled up and has no buckets
    // held, so every page would look as if it had gained.
    expect($trending())->toBe([]);

    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-17');

    expect($trending())->toBe([['pageUrlId' => (int) $about, 'count' => 5, 'change' => 4]]);
});

it('trends a page that gained views after a period counted in full with none', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');
    // The activity held from before this release is settled, as it is after the first rollup.
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    enableActivityCollection();
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    $about = (string) PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->createOne()->getKey();

    // The 17th to the 19th were rolled up and nobody came; the 20th brings five views.
    foreach (['2026-11-17', '2026-11-18', '2026-11-19'] as $day) {
        resolve(RollupActivitySubjectDaysAction::class)->execute($day);
    }

    recordSubject($site, ActivityBucketSubjectEnum::PageView, $about, '2026-11-20 09:00:00', 5);

    expect(resolve(ReadActivityRangeAction::class)->execute(
        [(int) $site->getKey()],
        'en',
        CarbonImmutable::parse('2026-11-19 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-20 00:00:00 UTC'),
        10,
    )->trendingPages)->toBe([['pageUrlId' => (int) $about, 'count' => 5, 'change' => 5]]);
});

it('trends a page only by the views it surely gained when the day before kept only its busiest pages', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    enableActivityCollection();
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    $page = static fn (): string => (string) PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->createOne()->getKey();
    $about = $page();
    $news = $page();

    // On the 19th the busiest pages had five views each, so About's four were counted as other
    // and News had none. On the 20th About has five and News twelve.
    foreach (range(1, RollupActivitySubjectDaysAction::MAX_SUBJECTS_PER_DAY) as $busy) {
        storeSubjectBucket($site, (string) (900000 + $busy), '2026-11-19 09:00:00', 5);
    }

    storeSubjectBucket($site, $about, '2026-11-19 09:00:00', 4);
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-19');
    recordSubject($site, ActivityBucketSubjectEnum::PageView, $about, '2026-11-20 09:00:00', 5);
    recordSubject($site, ActivityBucketSubjectEnum::PageView, $news, '2026-11-20 09:00:00', 12);

    // About may have had up to five views on the 19th, so it may not have gained. News gained
    // at least seven.
    expect(resolve(ReadActivityRangeAction::class)->execute(
        [(int) $site->getKey()],
        'en',
        CarbonImmutable::parse('2026-11-20 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-20 00:00:00 UTC'),
        10,
    )->trendingPages)->toBe([['pageUrlId' => (int) $news, 'count' => 12, 'change' => 7]]);
});

it("applies a busy site's cap on the day before only to that site's pages", function (): void {
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    enableActivityCollection();
    $language = Language::factory()->createOne(['code' => 'en']);
    $quiet = Site::factory()->createOne(['language_id' => $language->getKey()]);
    $busy = Site::factory()->createOne(['language_id' => $language->getKey()]);
    $page = static fn (Site $site): string => (string) PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->createOne()->getKey();
    $about = $page($quiet);
    $news = $page($busy);

    // On the 19th the quiet site was counted in full and About had no views. The busy site kept
    // only its busiest pages, five views each, so News could have had up to five under other.
    foreach (range(1, RollupActivitySubjectDaysAction::MAX_SUBJECTS_PER_DAY) as $busiest) {
        storeSubjectBucket($busy, (string) (900000 + $busiest), '2026-11-19 09:00:00', 5);
    }

    storeSubjectBucket($busy, $news, '2026-11-19 09:00:00', 4);
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-19');
    recordSubject($quiet, ActivityBucketSubjectEnum::PageView, $about, '2026-11-20 09:00:00', 10);
    recordSubject($busy, ActivityBucketSubjectEnum::PageView, $news, '2026-11-20 09:00:00', 12);

    // About gained all ten: the busy site's cap says nothing about the quiet site. News gained at
    // least seven.
    expect(resolve(ReadActivityRangeAction::class)->execute(
        [(int) $quiet->getKey(), (int) $busy->getKey()],
        'en',
        CarbonImmutable::parse('2026-11-20 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-20 00:00:00 UTC'),
        10,
    )->trendingPages)->toBe([
        ['pageUrlId' => (int) $about, 'count' => 10, 'change' => 10],
        ['pageUrlId' => (int) $news, 'count' => 12, 'change' => 7],
    ]);
});

it('counts a click named other with the clicks beyond the busiest, not instead of them', function (): void {
    CarbonImmutable::setTestNow('2026-11-11 00:30:00 UTC');
    $site = Site::factory()->createOne();

    $click = static fn (string $name, int $count): ActivityBucket => ActivityBucket::query()->create([
        'site_id' => $site->getKey(),
        'language' => 'en',
        'subject_type' => ActivityBucketSubjectEnum::Click,
        'subject_key' => $name,
        'bucket_started_at' => CarbonImmutable::parse('2026-11-10 09:00:00 UTC'),
        'count' => $count,
    ]);

    // The busiest clicks had three each, one a visitor named other had four, and a quiet one
    // fell beyond the busiest.
    foreach (range(1, RollupActivitySubjectDaysAction::MAX_SUBJECTS_PER_DAY) as $name) {
        $click('button-' . $name, 3);
    }

    $click(ActivitySource::OTHER, 4);
    $click('quiet', 1);
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-10');

    expect(ActivitySubjectDay::query()->where('subject_type', ActivityBucketSubjectEnum::Click->value)->sum('count'))->toEqual(RollupActivitySubjectDaysAction::MAX_SUBJECTS_PER_DAY * 3 + 4 + 1);
});

it('shows no trending pages while part of the period itself is unknown', function (): void {
    CarbonImmutable::setTestNow('2026-11-22 10:00:00 UTC');
    enableActivityCollection();
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    $about = (string) PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->createOne()->getKey();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, $about, '2026-11-18 09:00:00');

    // The period before, the 17th to the 19th, is rolled up whole.
    foreach (['2026-11-17', '2026-11-18', '2026-11-19', '2026-11-21'] as $day) {
        resolve(RollupActivitySubjectDaysAction::class)->execute($day);
    }

    // A lower retention given to the prune once removed every bucket held, so the 20th, inside
    // the period and never rolled up, can no longer be counted.
    ActivityBucket::query()->delete();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, $about, '2026-11-22 09:00:00', 5);

    expect(resolve(ReadActivityRangeAction::class)->execute(
        [(int) $site->getKey()],
        'en',
        CarbonImmutable::parse('2026-11-20 00:00:00 UTC'),
        CarbonImmutable::parse('2026-11-22 00:00:00 UTC'),
        10,
    )->trendingPages)->toBe([]);
});

it('prunes daily page and click rows with the other daily rollups', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');
    // The activity held from before this release is settled, as it is after the first rollup.
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    $site = Site::factory()->createOne();

    foreach (['2025-01-01', '2026-11-01'] as $day) {
        ActivitySubjectDay::query()->create([
            'site_id' => $site->getKey(),
            'language' => 'en',
            'day' => $day,
            'subject_type' => ActivityBucketSubjectEnum::PageView,
            'subject_key' => '42',
            'count' => 3,
        ]);
    }

    expect(resolve(PruneMetricDailyRollupsAction::class)->execute(days: 365, pretend: true))->toBe(1)
        ->and(ActivitySubjectDay::query()->count())->toBe(2)
        ->and(resolve(PruneMetricDailyRollupsAction::class)->execute(days: 365))->toBe(1)
        ->and(ActivitySubjectDay::query()->pluck('day')->map->toDateString()->all())->toBe(['2026-11-01']);
});

it('creates and drops the daily page and click table', function (): void {
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_11_29_000020_create_activity_subject_days_table.php';

    $migration->down();

    expect(Schema::hasTable('activity_subject_days'))->toBeFalse();

    $migration->up();

    expect(Schema::hasTable('activity_subject_days'))->toBeTrue()
        ->and(Schema::hasColumns('activity_subject_days', ['site_id', 'language', 'day', 'subject_type', 'subject_key', 'count']))->toBeTrue()
        ->and(collect(Schema::getIndexes('activity_subject_days'))->firstWhere('name', 'activity_subject_days_identity_unique'))
        ->toMatchArray(['columns' => ['day', 'site_id', 'language', 'subject_type', 'subject_key'], 'unique' => true]);
});
