<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildDashboardAnalyticsSnapshotAction;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Core\Actions\Activity\PruneActivityBucketsAction;
use Capell\Core\Actions\Activity\RecordActivityBucketAction;
use Capell\Core\Actions\Activity\RollupActivitySubjectDaysAction;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Carbon\CarbonImmutable;

/*
 * The raw activity buckets are kept for a day or so. The 30-day top pages, trending pages and
 * top clicks must still cover 30 days once the nightly rollup and prune have run.
 */
it('keeps the 30-day top pages, trending pages and top clicks once the raw buckets are pruned', function (): void {
    CarbonImmutable::setTestNow('2026-11-20 10:00:00 UTC');
    // The activity held from before this release is settled, as it is after the first rollup.
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    $settings = Mockery::mock(ActivitySettingsReader::class);
    $settings->allows('collectionEnabled')->andReturnTrue();
    $settings->allows('retentionDays')->andReturn(1);
    $settings->allows('visitorRetentionDays')->andReturn(30);
    app()->instance(ActivitySettingsReader::class, $settings);

    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    $about = PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->state(['url' => '/about'])->createOne();
    $offers = PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->state(['url' => '/offers'])->createOne();
    $record = resolve(RecordActivityBucketAction::class);

    $views = [
        // The 30 days before this period: /offers was the busier page.
        '2026-10-12 09:00:00' => [$about->getKey() => 5, $offers->getKey() => 30],
        // Inside the period, well past raw retention: /about is now the busier page.
        '2026-11-10 09:00:00' => [$about->getKey() => 20, $offers->getKey() => 3],
        // Today, still raw.
        '2026-11-20 09:00:00' => [$offers->getKey() => 2],
    ];

    foreach ($views as $at => $pages) {
        foreach ($pages as $pageUrlId => $count) {
            for ($i = 0; $i < $count; $i++) {
                $record->execute($site, 'en', ActivityBucketSubjectEnum::PageView, (string) $pageUrlId, CarbonImmutable::parse($at . ' UTC'));
            }
        }
    }

    for ($i = 0; $i < 4; $i++) {
        $record->execute($site, 'en', ActivityBucketSubjectEnum::Click, $about->getKey() . ' /pricing', CarbonImmutable::parse('2026-11-10 09:00:00 UTC'));
    }

    // The nightly rollup has run for each past day, then the real prune. Trending needs every
    // day of the previous period rolled up, so the quiet days are rolled up too.
    foreach (['2026-10-12', '2026-11-10'] as $day) {
        artisanCommand('capell:activity:rollup', ['--day' => $day])->assertSuccessful();
    }

    for ($day = CarbonImmutable::parse('2026-09-22'); $day->lessThan(CarbonImmutable::parse('2026-11-20')); $day = $day->addDay()) {
        if (! in_array($day->toDateString(), ['2026-10-12', '2026-11-10'], true)) {
            resolve(RollupActivitySubjectDaysAction::class)->execute($day->toDateString());
        }
    }

    resolve(PruneActivityBucketsAction::class)->execute(days: 1);

    expect(ActivityBucket::query()->where('bucket_started_at', '<', '2026-11-19 00:00:00')->exists())->toBeFalse();

    $snapshot = resolve(BuildDashboardAnalyticsSnapshotAction::class)
        ->handle(ScopedAdminUser::make(collect([$site->getKey()])), 'last_30_days');

    expect($snapshot->topPages)->toBe([
        ['url' => '/about', 'count' => 20],
        ['url' => '/offers', 'count' => 5],
    ])
        ->and($snapshot->trendingPages)->toBe([
            ['url' => '/about', 'count' => 20, 'change' => 15],
        ])
        ->and(array_map(static fn (array $click): array => [$click['page'], $click['name'], $click['count']], $snapshot->topClicks))->toBe([
            ['/about', '/pricing', 4],
        ]);
});
