<?php

declare(strict_types=1);

use Capell\Core\Actions\Activity\PruneActivityBucketsAction;
use Capell\Core\Actions\Activity\ReadActivityRangeAction;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Actions\Metrics\PruneMetricDailyRollupsAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\ActivitySourceTypeEnum;
use Capell\Core\Enums\Metrics\MetricCollectionRunStatus;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\Language;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivitySource;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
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

it('keeps the stored rows when the day is rolled up again after the prune removed part of it', function (): void {
    $site = Site::factory()->createOne();
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-10 01:00:00', 5);
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '42', '2026-11-10 20:00:00', 2);
    recordSubject($site, ActivityBucketSubjectEnum::PageView, '43', '2026-11-10 01:00:00', 3);
    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-10');

    // The retention cutoff falls at noon, so the morning buckets go and the evening ones stay.
    CarbonImmutable::setTestNow('2026-11-11 12:00:00 UTC');
    enableActivityCollection();
    artisanCommand('capell:activity:rollup', ['--day' => '2026-11-10'])->assertSuccessful();
    resolve(PruneActivityBucketsAction::class)->execute(days: 1);

    expect((int) ActivityBucket::query()->sum('count'))->toBe(2);

    resolve(RollupActivitySubjectDaysAction::class)->execute('2026-11-10');

    expect(subjectDayRows('2026-11-10'))->toBe([
        [ActivityBucketSubjectEnum::PageView->value, '42', 7],
        [ActivityBucketSubjectEnum::PageView->value, '43', 3],
    ]);
});

it('keeps the busiest names a day and counts the rest as other, so the total stays true', function (): void {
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
        ->expectsOutputToContain('2026-11-17: ')
        ->expectsOutputToContain('2026-11-19: ')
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

it('prunes daily page and click rows with the other daily rollups', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');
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
