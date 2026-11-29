<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildDashboardAnalyticsSnapshotAction;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsInsightsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsOverviewFilamentWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Tests\Support\ScopedAdminUser;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

it('limits a site-scoped dashboard snapshot to assigned sites', function (): void {
    $assignedSite = Site::factory()->createOne();
    $otherSite = Site::factory()->createOne();
    $bucketTime = CarbonImmutable::now('UTC')->subMinutes(5);

    ActivityBucket::query()->create([
        'site_id' => $assignedSite->getKey(),
        'language' => 'en',
        'subject_type' => ActivityBucketSubjectEnum::PageView,
        'subject_key' => '1',
        'bucket_started_at' => $bucketTime,
        'count' => 3,
    ]);
    ActivityBucket::query()->create([
        'site_id' => $otherSite->getKey(),
        'language' => 'en',
        'subject_type' => ActivityBucketSubjectEnum::PageView,
        'subject_key' => '2',
        'bucket_started_at' => $bucketTime,
        'count' => 7,
    ]);

    $actor = ScopedAdminUser::make(collect([$assignedSite->getKey()]));
    $action = resolve(BuildDashboardAnalyticsSnapshotAction::class);

    expect($action->handle($actor, 'today')->totalViews)->toBe(3)
        ->and($action->handle($actor, 'today', $otherSite->getKey())->totalViews)->toBe(0);
});

it('allows a global administrator to see the all-sites dashboard snapshot', function (): void {
    $firstSite = Site::factory()->createOne();
    $secondSite = Site::factory()->createOne();
    $bucketTime = CarbonImmutable::now('UTC')->subMinutes(5);

    foreach ([$firstSite, $secondSite] as $index => $site) {
        ActivityBucket::query()->create([
            'site_id' => $site->getKey(),
            'language' => 'en',
            'subject_type' => ActivityBucketSubjectEnum::PageView,
            'subject_key' => (string) ($index + 1),
            'bucket_started_at' => $bucketTime,
            'count' => 2,
        ]);
    }

    $actor = test()->createUserWithRole('super_admin');

    expect(resolve(BuildDashboardAnalyticsSnapshotAction::class)->handle($actor, 'today')->totalViews)->toBe(4);
});

it('keeps current-day live views, searches, and trend data in the selected period', function (): void {
    $site = Site::factory()->createOne();
    $now = CarbonImmutable::now('UTC');
    ActivityBucket::query()->create([
        'site_id' => $site->getKey(),
        'language' => 'en',
        'subject_type' => ActivityBucketSubjectEnum::PageView,
        'subject_key' => '1',
        'bucket_started_at' => $now->subMinutes(5),
        'count' => 2,
    ]);
    ActivityBucket::query()->create([
        'site_id' => $site->getKey(),
        'language' => 'en',
        'subject_type' => ActivityBucketSubjectEnum::PageView,
        'subject_key' => '2',
        'bucket_started_at' => $now->subDays(6),
        'count' => 5,
    ]);
    ActivityBucket::query()->create([
        'site_id' => $site->getKey(),
        'language' => 'en',
        'subject_type' => ActivityBucketSubjectEnum::SearchTerm,
        'subject_key' => 'pricing',
        'bucket_started_at' => $now->subMinutes(5),
        'count' => 3,
    ]);
    $settings = AdminSettings::instance();
    $settings->analytics_search_collection_enabled = true;
    $settings->save();

    $snapshot = resolve(BuildDashboardAnalyticsSnapshotAction::class)
        ->handle(test()->createUserWithRole('super_admin'), 'this_week', $site->getKey());

    expect($snapshot->totalViews)->toBe(7)
        ->and($snapshot->recentViews)->toBe(2)
        ->and($snapshot->searches)->toBe(3)
        ->and($snapshot->topSearchTerms)->toBe([['term' => 'pricing', 'count' => 3]])
        ->and(array_column($snapshot->trend, 'views'))->toContain(2)
        ->and(array_column($snapshot->trend, 'searches'))->toContain(3);
});

it('applies the language filter to both summary and trend data', function (): void {
    $site = Site::factory()->createOne();
    $bucketTime = CarbonImmutable::now('UTC')->subMinutes(5);

    foreach ([['en', 4], ['fr', 9]] as [$language, $count]) {
        ActivityBucket::query()->create([
            'site_id' => $site->getKey(),
            'language' => $language,
            'subject_type' => ActivityBucketSubjectEnum::PageView,
            'subject_key' => '1',
            'bucket_started_at' => $bucketTime,
            'count' => $count,
        ]);
    }

    $snapshot = resolve(BuildDashboardAnalyticsSnapshotAction::class)
        ->handle(test()->createUserWithRole('super_admin'), 'today', $site->getKey(), 'fr');

    expect($snapshot->totalViews)->toBe(9)
        ->and(array_column($snapshot->trend, 'views'))->toContain(9)
        ->and(array_column($snapshot->trend, 'searches'))->toContain(0);
});

/** @return array{site: Site, about: int, offers: int} */
function dashboardClickSiteForTest(): array
{
    $language = Language::factory()->createOne(['code' => 'en']);
    $site = Site::factory()->createOne(['language_id' => $language->getKey()]);
    $page = Page::factory()->site($site)->createOne();
    $about = PageUrl::factory()->page($page)->language($language)->site($site)->state(['url' => '/about'])->createOne();
    $offers = PageUrl::factory()->page(Page::factory()->site($site)->createOne())->language($language)->site($site)->state(['url' => '/offers'])->createOne();
    $bucketTime = CarbonImmutable::now('UTC')->subMinutes(5);

    foreach ([
        $about->getKey() . ' /pricing' => 5,
        $about->getKey() . ' external:partner.example.com' => 2,
        $offers->getKey() . ' track:hero-signup' => 7,
        $about->getKey() . ' mailto' => 1,
    ] as $key => $count) {
        ActivityBucket::query()->create([
            'site_id' => $site->getKey(),
            'language' => 'en',
            'subject_type' => ActivityBucketSubjectEnum::Click,
            'subject_key' => $key,
            'bucket_started_at' => $bucketTime,
            'count' => $count,
        ]);
    }

    return ['site' => $site, 'about' => (int) $about->getKey(), 'offers' => (int) $offers->getKey()];
}

it('counts clicks and names the top clicks by control and page, never by a raw key', function (): void {
    $fixture = dashboardClickSiteForTest();
    $otherSite = Site::factory()->createOne();
    ActivityBucket::query()->create([
        'site_id' => $otherSite->getKey(),
        'language' => 'en',
        'subject_type' => ActivityBucketSubjectEnum::Click,
        'subject_key' => $fixture['about'] . ' button',
        'bucket_started_at' => CarbonImmutable::now('UTC')->subMinutes(5),
        'count' => 50,
    ]);

    $snapshot = resolve(BuildDashboardAnalyticsSnapshotAction::class)
        ->handle(ScopedAdminUser::make(collect([$fixture['site']->getKey()])), 'today');

    expect($snapshot->clicks)->toBe(15)
        ->and($snapshot->totalViews)->toBe(0)
        ->and($snapshot->topClicks)->toBe([
            ['page' => '/offers', 'name' => 'track:hero-signup', 'label' => 'hero-signup', 'count' => 7],
            ['page' => '/about', 'name' => '/pricing', 'label' => '/pricing', 'count' => 5],
            ['page' => '/about', 'name' => 'external:partner.example.com', 'label' => 'Link to partner.example.com', 'count' => 2],
            ['page' => '/about', 'name' => 'mailto', 'label' => 'Email link', 'count' => 1],
        ]);
});

it('fills the top clicks from the next rows when a leading row names a page that is gone', function (): void {
    $fixture = dashboardClickSiteForTest();
    $settings = AdminSettings::instance();
    $settings->analytics_top_n_limit = 2;
    $settings->save();

    $missingPageUrlId = (int) PageUrl::query()->max('id') + 100;

    foreach ([' button' => 90, ' link' => 80] as $name => $count) {
        ActivityBucket::query()->create([
            'site_id' => $fixture['site']->getKey(),
            'language' => 'en',
            'subject_type' => ActivityBucketSubjectEnum::Click,
            'subject_key' => $missingPageUrlId . $name,
            'bucket_started_at' => CarbonImmutable::now('UTC')->subMinutes(5),
            'count' => $count,
        ]);
    }

    $snapshot = resolve(BuildDashboardAnalyticsSnapshotAction::class)
        ->handle(ScopedAdminUser::make(collect([$fixture['site']->getKey()])), 'today');

    expect(array_column($snapshot->topClicks, 'name'))->toBe(['track:hero-signup', '/pricing']);
});

it('shows clicks on the analytics overview and top clicks in the insights', function (): void {
    dashboardClickSiteForTest();
    test()->actingAs(test()->createUserWithRole('super_admin'));

    Livewire::test(AnalyticsOverviewFilamentWidget::class)
        ->assertSee(__('capell-admin::dashboard.analytics_clicks'))
        ->assertSee('15');

    Livewire::test(AnalyticsInsightsFilamentWidget::class)
        ->assertDontSee(__('capell-admin::dashboard.analytics_no_insights'))
        ->assertSeeInOrder([
            __('capell-admin::dashboard.analytics_top_clicks'),
            'hero-signup',
            'on /offers',
            'Link to partner.example.com',
            'Email link',
        ]);
});
