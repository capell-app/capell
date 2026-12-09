<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildDashboardAttentionAction;
use Capell\Admin\Actions\Reports\BuildAccessibilityReadinessReportAction;
use Capell\Admin\Actions\Reports\BuildPublishingReadinessReportAction;
use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Enums\Reports\ReportFindingCategory;
use Capell\Admin\Enums\Reports\ReportFindingSeverity;
use Capell\Admin\Support\Reports\ReportFindingStore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('admin', 'reports');

function feedFinding(ReportFindingSeverity $severity, string $title): ReportFindingData
{
    return new ReportFindingData(severity: $severity, title: $title, description: $title . ' description', recordLabel: $title, actionLabel: 'Open', url: '/admin');
}

it('fills the publishing slice per site when the report is built, and clears it once the page is fixed', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $other = Site::factory()->createOne();
    $page = Page::factory()->createOne(['site_id' => $site->id]);
    $page->forceFill(['visible_from' => now()->subWeek(), 'visible_until' => now()->subDay()])->save();
    $store = resolve(ReportFindingStore::class);

    BuildPublishingReadinessReportAction::run();

    $slice = $store->slice(ReportFindingCategory::PublishingReadiness, $site->id);
    expect($slice)->not->toBeEmpty()
        ->and($slice[0]->severity)->toBe(ReportFindingSeverity::Critical)
        ->and($slice[0]->id)->toStartWith('publishing-' . $page->id . '-')
        ->and($store->slice(ReportFindingCategory::PublishingReadiness, $other->id))->toBe([])
        ->and($store->refreshedAt(ReportFindingCategory::PublishingReadiness, $other->id))->not->toBeNull();

    $page->forceFill(['visible_until' => null])->save();
    BuildPublishingReadinessReportAction::run();

    expect(array_filter(
        $store->slice(ReportFindingCategory::PublishingReadiness, $site->id),
        fn (ReportFindingData $finding): bool => $finding->title === __('capell-admin::reports.publishing_readiness_expired_title'),
    ))->toBe([]);
});

it('fills the accessibility slice when the report is built', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $page = Page::factory()->createOne(['site_id' => $site->id]);
    $page->pageUrls()->update(['status' => false]);

    BuildAccessibilityReadinessReportAction::run();

    $ids = array_map(fn (ReportFindingData $finding): ?string => $finding->id, resolve(ReportFindingStore::class)->slice(ReportFindingCategory::AccessibilityReadiness, $site->id));
    expect($ids)->toContain('accessibility.url.localized-broken');
});

it('shows the tile from the shared store, only for the sites a person may see', function (): void {
    $owned = Site::factory()->createOne();
    $foreign = Site::factory()->createOne();
    $actor = test()->createUser();
    $actor->assignedSiteIds = collect([$owned->id]);
    Permission::findOrCreate('ViewAny:Page', 'web');
    $actor->givePermissionTo('ViewAny:Page');
    test()->actingAs($actor);
    $store = resolve(ReportFindingStore::class);
    $store->replace(ReportFindingCategory::AccessibilityReadiness, $owned->id, [feedFinding(ReportFindingSeverity::Warning, 'Owned warning')]);
    $store->replace(ReportFindingCategory::PublishingReadiness, $owned->id, [feedFinding(ReportFindingSeverity::Critical, 'Owned critical')]);
    $store->replace(ReportFindingCategory::PublishingReadiness, $foreign->id, [feedFinding(ReportFindingSeverity::Critical, 'Foreign critical')]);

    $titles = array_map(fn (ReportFindingData $finding): string => $finding->title, BuildDashboardAttentionAction::run($actor));

    expect($titles)->toBe(['Owned critical', 'Owned warning']);
});

it('says how fresh the tile is, and checks the pages itself when the store is empty or stale', function (): void {
    $site = Site::factory()->createOne();
    $actor = test()->createUserWithRole('super_admin');
    test()->actingAs($actor);
    $page = Page::factory()->createOne(['site_id' => $site->id]);
    $page->pageUrls()->update(['status' => false]);
    $action = BuildDashboardAttentionAction::make();
    $store = resolve(ReportFindingStore::class);

    expect($action->refreshedAt($actor))->toBeNull()
        ->and($action->handle($actor)[0]->id)->toStartWith('page-setup-');

    $store->replace(ReportFindingCategory::PublishingReadiness, $site->id, [feedFinding(ReportFindingSeverity::Critical, 'From the store')]);

    expect($action->refreshedAt($actor))->not->toBeNull()
        ->and($action->handle($actor)[0]->title)->toBe('From the store');

    Date::setTestNow(now()->addHours(7));
    expect($action->refreshedAt($actor))->toBeNull()
        ->and($action->handle($actor)[0]->id)->toStartWith('page-setup-');
    Date::setTestNow();
});

it('refreshes both reports as a global administrator from the scheduled command', function (): void {
    $site = Site::factory()->createOne();
    $page = Page::factory()->createOne(['site_id' => $site->id]);
    $page->pageUrls()->update(['status' => false]);
    test()->createUserWithRole('super_admin');

    artisanCommand('capell:refresh-report-findings')->assertSuccessful();

    $store = resolve(ReportFindingStore::class);
    expect($store->refreshedAt(ReportFindingCategory::PublishingReadiness, $site->id))->not->toBeNull()
        ->and($store->refreshedAt(ReportFindingCategory::AccessibilityReadiness, $site->id))->not->toBeNull()
        ->and($store->slice(ReportFindingCategory::AccessibilityReadiness, $site->id))->not->toBeEmpty();
});

it('fails when there is no global administrator to run the reports as', function (): void {
    artisanCommand('capell:refresh-report-findings')->assertFailed();
});

it('schedules the refresh hourly with the usual scheduler guards', function (): void {
    $events = array_values(array_filter(
        resolve(Schedule::class)->events(),
        fn (Event $event): bool => str_contains((string) $event->command, 'capell:refresh-report-findings'),
    ));

    expect($events)->toHaveCount(1)
        ->and($events[0]->getExpression())->toBe('0 * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->onOneServer)->toBeTrue();
});
