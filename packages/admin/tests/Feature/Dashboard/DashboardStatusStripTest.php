<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\BuildDashboardAlertsAction;
use Capell\Admin\Actions\Dashboard\BuildDashboardAnalyticsSnapshotAction;
use Capell\Admin\Actions\Dashboard\BuildDashboardKpisAction;
use Capell\Admin\Actions\Dashboard\BuildWorkFirstPublishingAction;
use Capell\Admin\Actions\SyncDashboardFilamentWidgetSettingsAction;
use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardKpiContributor;
use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Data\Dashboard\DashboardAlertData;
use Capell\Admin\Data\Dashboard\DashboardAlertSignalData;
use Capell\Admin\Data\Dashboard\DashboardApprovalsData;
use Capell\Admin\Data\Dashboard\DashboardKpiData;
use Capell\Admin\Enums\DashboardAlertStateEnum;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardKpisFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardScheduledPublishingTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTopPagesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Support\Dashboard\Alerts\HealthDashboardAlertContributor;
use Capell\Admin\Tests\Fixtures\Models\RealSiteScopedAdminResourceUser;
use Capell\Admin\Tests\Support\MarketplaceUpdateAdvisorySnapshotTable;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\Metrics\ActivityBucketsDailyMetricsCollector;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class);

/** Asserts a dashboard card carries the given state, whatever the attribute line breaks. */
function statusStripCard(string $kind, string $key, string $attribute, string $value, bool $present = true): Closure
{
    return static function (Testable $component) use ($kind, $key, $attribute, $value, $present): void {
        $pattern = sprintf('/data-%s-card="%s"\s+data-%s="%s"/', $kind, $key, $attribute, $value);
        expect((bool) preg_match($pattern, (string) $component->html()))->toBe($present);
    };
}

beforeEach(function (): void {
    Site::factory()->createOne();
    MarketplaceUpdateAdvisorySnapshotTable::ensure();
    if (! Schema::hasTable('failed_jobs')) {
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }
});

/**
 * @param  list<array<string, string>>  $advisories
 * @param  list<array<string, string>>  $updates
 */
function statusStripSnapshot(array $advisories, array $updates = []): void
{
    DB::table('marketplace_update_advisory_snapshots')->insert([
        'source' => 'heartbeat',
        'checked_at' => now(),
        'advisories' => json_encode($advisories, JSON_THROW_ON_ERROR),
        'updates' => json_encode($updates, JSON_THROW_ON_ERROR),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function statusStripHealth(int $failing, int $critical = 0, int $warnings = 0): void
{
    $siteId = Site::query()->orderBy('name')->value('id');
    $key = HealthDashboardAlertContributor::checksCacheKey(is_numeric($siteId) ? (int) $siteId : null);
    Cache::forget($key);
    Cache::flexible($key, [300, 3600], static fn (): array => ['failing' => $failing, 'warnings' => $warnings, 'critical' => $critical, 'total' => 6]);
}

it('leads an administrator dashboard with the status strip, and the KPI row once added', function (): void {
    test()->actingAsAdmin();

    // Installation reconciles missing widget keys before the first dashboard request.
    SyncDashboardFilamentWidgetSettingsAction::run();
    // Recent changes is left out until there is a change to list.
    Page::factory()->createOne(['site_id' => Site::query()->value('id')]);

    $page = Livewire::test(CapellDashboard::class)
        ->assertSuccessful()
        ->assertSeeLivewire(DashboardAlertsFilamentWidget::class)
        ->assertDontSeeLivewire(DashboardKpisFilamentWidget::class)
        ->assertSeeLivewire(DashboardRecentChangesTable::class);

    Livewire::test(CapellDashboard::class)->callAction('addDashboardWidget', data: ['widgets' => [DashboardKpisFilamentWidget::class]]);
    Livewire::test(CapellDashboard::class)->assertSeeLivewire(DashboardKpisFilamentWidget::class);

    // Rendered once, at the top, never again inside the "More panels" section.
    expect(substr_count((string) $page->html(), 'wire:name="capell.admin.filament.widgets.dashboard.dashboard-alerts-filament-widget"'))->toBe(1);
});

it('marks each card amber or red when something needs attention', function (): void {
    test()->actingAsAdmin();
    statusStripHealth(failing: 2);
    DB::table('failed_jobs')->insert(['uuid' => 'job-1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'boom', 'failed_at' => now()->subDay()]);
    statusStripSnapshot(
        advisories: [['notice_id' => 'SA-1', 'type' => 'security', 'severity' => 'critical', 'title' => 'Editor bypass']],
        updates: [['notice_id' => 'u-1', 'type' => 'update', 'title' => 'Blog 1.5.0']],
    );

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->assertOk()
        ->tap(statusStripCard('status', 'health', 'state', 'attention'))
        ->assertSee('2 failing checks · 1 failed job this week')
        ->tap(statusStripCard('status', 'updates', 'state', 'critical'))
        ->assertSee('1 security advisory · 1 package update available')
        ->tap(statusStripCard('status', 'content', 'state', 'healthy'))
        ->assertSee(__('capell-admin::dashboard.alerts.heading'));
});

it('counts the same failing checks as Site health', function (): void {
    test()->actingAsAdmin();
    config()->set('app.debug', true);

    $failing = resolve(SiteHealthPage::class)->summary()[0]->value;

    expect($failing)->toBeGreaterThan(0);

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->assertOk()
        ->assertSee(trans_choice('capell-admin::dashboard.alerts.health.checks_failing', (int) $failing, ['count' => $failing]))
        ->tap(statusStripCard('status', 'health', 'state', 'attention'));
});

it('keeps the Health card when a package cannot give its part of the report', function (): void {
    test()->actingAsAdmin();
    config()->set('queue.default', 'sync');
    app()->bind('status-strip-broken-extender', fn (): SiteHealthReportExtender => new class implements SiteHealthReportExtender
    {
        public function sections(): array
        {
            throw new RuntimeException('This part of the report is broken.');
        }
    });
    app()->tag(['status-strip-broken-extender'], SiteHealthReportExtender::TAG);

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->assertOk()
        ->assertSee('the health checks could not be read')
        ->assertDontSee('All checks pass')
        ->tap(statusStripCard('status', 'health', 'state', 'unavailable'));
});

it('does not say that all checks pass while Site health has suggestions', function (): void {
    test()->actingAsAdmin();
    config()->set('queue.default', 'sync');
    statusStripHealth(failing: 0, warnings: 3);

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->assertOk()
        ->assertSee('Nothing is failing. Site health has 3 suggestions.')
        ->assertDontSee('All checks pass')
        ->tap(statusStripCard('status', 'health', 'state', 'healthy'));
});

it('extends the native publishing schedule to fourteen days without changing the seven day publishing summary', function (): void {
    Date::setTestNow(today()->addHours(12));
    try {
        test()->actingAsAdmin();
        $site = Site::factory()->createOne();
        $soon = Page::withoutEvents(fn () => Page::factory()->createOne(['site_id' => $site->id, 'visible_from' => now()->addDays(2)]));
        $later = Page::withoutEvents(fn () => Page::factory()->createOne(['site_id' => $site->id, 'visible_from' => now()->addDays(12)]));

        $boundary = Page::withoutEvents(fn () => Page::factory()->createOne(['site_id' => $site->id, 'name' => 'Final horizon item', 'visible_from' => now()->addDays(14)->subMinute()]));

        $actor = test()->authenticatedUser();
        expect(array_column(BuildWorkFirstPublishingAction::run($actor, $site->id, null), 'pageId'))->toBe([$soon->id])
            ->and(array_column(BuildWorkFirstPublishingAction::run($actor, $site->id, null, 14), 'pageId'))->toBe([$soon->id, $later->id, $boundary->id]);

        Livewire::test(DashboardScheduledPublishingTable::class, ['pageFilters' => ['site_id' => $site->id]])
            ->assertOk()
            ->assertSee(__('capell-admin::dashboard.scheduled_publishing'))
            ->assertSee('Final horizon item');
    } finally {
        Date::setTestNow();
    }
});

it('shows scheduled pages only for a header site that has some', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->createOne();
    $empty = Site::factory()->createOne();
    Page::withoutEvents(fn () => Page::factory()->createOne(['site_id' => $site->id, 'visible_from' => now()->addDays(12)]));
    SyncDashboardFilamentWidgetSettingsAction::run();

    Livewire::test(CapellDashboard::class)
        ->assertSeeLivewire(DashboardScheduledPublishingTable::class);

    session()->put('capell.current_site_id', $empty->id);
    Livewire::test(CapellDashboard::class)
        ->assertDontSeeLivewire(DashboardScheduledPublishingTable::class);

    session()->put('capell.current_site_id', $site->id);
    Livewire::test(CapellDashboard::class)
        ->assertSeeLivewire(DashboardScheduledPublishingTable::class);
});

it('remounts scoped native tables when the dashboard period changes', function (): void {
    test()->actingAsAdmin();
    $dashboard = Livewire::test(CapellDashboard::class);
    $dashboard->set('filters.date_range', 'this_week');

    $before = $dashboard->instance()->getWidgetsSchemaComponents([DashboardRecentChangesTable::class])[0]->getKey(isAbsolute: false);
    $dashboard->set('filters.date_range', 'last_30_days');
    $after = $dashboard->instance()->getWidgetsSchemaComponents([DashboardRecentChangesTable::class])[0]->getKey(isAbsolute: false);

    expect($after)->not->toBe($before);
});

it('keeps native traffic and top pages within the sites where the actor has analytics authority', function (): void {
    $registrar = resolve(PermissionRegistrar::class);
    $oldRole = config('capell.roles.administrator');
    config(['permission.teams' => true, 'capell.roles.administrator' => 'native-analytics-admin']);
    $registrar->teams = true;
    $registrar->setPermissionsTeamId(null);
    $registrar->forgetCachedPermissions();
    try {
        $siteA = Site::factory()->createOne();
        $siteB = Site::factory()->createOne();
        $admin = Role::query()->firstOrCreate(['name' => 'native-analytics-admin', 'guard_name' => 'web']);
        $editor = Role::query()->firstOrCreate(['name' => 'native-analytics-editor', 'guard_name' => 'web']);
        foreach (['ViewAny:Page', 'View:Page'] as $ability) {
            $permission = Permission::findOrCreate($ability, 'web');
            $admin->givePermissionTo($permission);
            $editor->givePermissionTo($permission);
        }

        $actor = new RealSiteScopedAdminResourceUser;
        $actor->forceFill(['name' => 'Mixed site roles', 'email' => fake()->unique()->safeEmail(), 'password' => bcrypt('password')])->save();
        $actor->refresh();
        $actor->assignRoleForSite($siteA, $admin);
        $actor->assignRoleForSite($siteB, $editor);
        $registrar->setPermissionsTeamId($siteB->id);
        test()->actingAs($actor);
        SyncDashboardFilamentWidgetSettingsAction::run();
        $definitionHash = resolve(ActivityBucketsDailyMetricsCollector::class)->definitions()[0]->semanticHash();
        $runId = DB::table('metric_collection_runs')->insertGetId(['day' => CarbonImmutable::today('UTC')->subDays(2)->toDateString(), 'owner_package' => ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE, 'collector_key' => ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, 'definition_hash' => $definitionHash, 'status' => 'completed', 'started_at' => now(), 'completed_at' => now()]);
        foreach ([[$siteA, 3, 2, '/allowed-native-page'], [$siteB, 900, 700, '/private-native-page']] as [$site, $raw, $rollup, $path]) {
            SiteDomain::factory()->site($site)->language($site->language)->createOne(['default' => true]);
            $page = Page::withoutEvents(fn () => Page::factory()->site($site)->createOne());
            $url = PageUrl::factory()->page($page)->language($site->language)->site($site)->state(['url' => $path])->createOne();
            ActivityBucket::query()->create(['site_id' => $site->id, 'language' => $site->language->code, 'subject_type' => ActivityBucketSubjectEnum::PageView, 'subject_key' => (string) $url->id, 'bucket_started_at' => CarbonImmutable::yesterday('UTC')->addHours(12), 'count' => $raw]);
            DB::table('metric_daily_rollups')->insert(['metric_collection_run_id' => $runId, 'day' => CarbonImmutable::today('UTC')->subDays(2)->toDateString(), 'owner_package' => ActivityBucketsDailyMetricsCollector::OWNER_PACKAGE, 'collector_key' => ActivityBucketsDailyMetricsCollector::COLLECTOR_KEY, 'metric_key' => ActivityBucketsDailyMetricsCollector::PAGE_VIEWS_METRIC, 'scope_key' => 'native-permission-' . $site->id, 'scope_type' => 'site', 'site_id' => $site->id, 'site_uuid' => $site->uuid, 'language' => $site->language->code, 'timezone' => 'UTC', 'day_starts_at' => '00:00:00', 'unit' => 'count', 'value_type' => 'integer', 'value' => (string) $rollup, 'point_state' => 'present', 'definition_hash' => $definitionHash, 'created_at' => now(), 'updated_at' => now()]);
        }

        $action = resolve(BuildDashboardAnalyticsSnapshotAction::class);
        $start = CarbonImmutable::today('UTC')->subDays(30);
        $end = CarbonImmutable::today('UTC');
        expect(array_sum($action->dailyViews($actor, $start, $end, null, null)))->toBe(5)
            ->and(array_sum($action->dailyViews($actor, $start, $end, $siteA->id, null)))->toBe(5)
            ->and($action->dailyViews($actor, $start, $end, $siteB->id, null))->toBe([])
            ->and(DashboardTrafficChart::hasRecordedVisits($actor, 'last_30_days', $siteB->id, null))->toBeFalse();
        Livewire::test(DashboardTrafficChart::class, ['pageFilters' => ['site_id' => null, 'date_range' => 'last_30_days']])->assertSee('5 views.');
        Livewire::test(DashboardTrafficChart::class, ['pageFilters' => ['site_id' => $siteB->id, 'date_range' => 'last_30_days']])->assertSee(__('capell-admin::dashboard.traffic_no_visits'));
        Livewire::test(DashboardTopPagesTable::class, ['pageFilters' => ['site_id' => null, 'date_range' => 'last_30_days']])->assertSee('/allowed-native-page')->assertDontSee('/private-native-page');
        Livewire::test(DashboardTopPagesTable::class, ['pageFilters' => ['site_id' => $siteB->id, 'date_range' => 'last_30_days']])->assertDontSee('/private-native-page');
        expect($registrar->getPermissionsTeamId())->toBe($siteB->id);
        $actor->removeRoleForSite($siteA, $admin);
        expect($action->dailyViews($actor, $start, $end, null, null))->toBe([])
            ->and(DashboardTrafficChart::hasRecordedVisits($actor, 'last_30_days', null, null))->toBeFalse();
    } finally {
        auth()->logout();
        $registrar->setPermissionsTeamId(null);
        $registrar->teams = false;
        $registrar->forgetCachedPermissions();
        config(['permission.teams' => false, 'capell.roles.administrator' => $oldRole]);
    }
});

it('counts the actors assigned review in the content status', function (): void {
    test()->actingAsAdmin();
    app()->instance(DashboardApprovalsDataProvider::class, new class implements DashboardApprovalsDataProvider
    {
        #[Override]
        public function build(Authenticatable $actor, ?int $siteId, int $limit, ?string $language = null, array $retainedPageIds = []): DashboardApprovalsData
        {
            return new DashboardApprovalsData(true, true, false, $limit > 0 ? 1 : 0, 0, null, []);
        }
    });

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->tap(statusStripCard('status', 'content', 'state', 'attention'))
        ->assertSee('1 draft awaiting review');
});

it('shows every Core card green with its all-clear line when nothing needs anyone', function (): void {
    test()->actingAsAdmin();
    statusStripHealth(failing: 0);
    statusStripSnapshot(advisories: []);

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->tap(statusStripCard('status', 'health', 'state', 'healthy'))
        ->assertSee(trans_choice('capell-admin::dashboard.alerts.health.healthy', 0))
        ->tap(statusStripCard('status', 'updates', 'state', 'healthy'))
        ->assertSee(__('capell-admin::dashboard.alerts.updates.healthy'))
        ->tap(statusStripCard('status', 'content', 'state', 'healthy'));
});

it('says updates have not been checked rather than calling them healthy', function (): void {
    test()->actingAsAdmin();
    statusStripHealth(failing: 0);

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->tap(statusStripCard('status', 'updates', 'state', 'unavailable'))
        ->assertSee(__('capell-admin::dashboard.alerts.updates.not_checked'));
});

it('hides health and update cards from people who cannot act on them', function (): void {
    test()->actingAsUser();
    statusStripHealth(failing: 3, critical: 1);

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->assertDontSeeHtml('data-status-card="health"')
        ->assertDontSeeHtml('data-status-card="updates"')
        ->assertSeeHtml('data-status-card="content"');
});

it('merges a package signal into a Core card and skips a contributor that fails', function (): void {
    test()->actingAsAdmin();
    statusStripHealth(failing: 0);
    statusStripSnapshot(advisories: []);
    app()->bind('test.licence-alert', fn (): DashboardAlertContributor => new class implements DashboardAlertContributor
    {
        public function alerts(Authenticatable $actor, ?int $siteId): array
        {
            return [new DashboardAlertData('updates', 'ignored', 'ignored', [new DashboardAlertSignalData('licence', 'Licence expired', 1, DashboardAlertStateEnum::Critical)])];
        }
    });
    app()->bind('test.broken-alert', fn (): DashboardAlertContributor => new class implements DashboardAlertContributor
    {
        public function alerts(Authenticatable $actor, ?int $siteId): array
        {
            throw new RuntimeException('package down');
        }
    });
    app()->tag(['test.licence-alert', 'test.broken-alert'], DashboardAlertContributor::TAG);

    Livewire::test(DashboardAlertsFilamentWidget::class)
        ->tap(statusStripCard('status', 'updates', 'state', 'critical'))
        ->assertSee('Licence expired')
        ->assertSee(__('capell-admin::dashboard.alerts.updates.title'))
        ->tap(statusStripCard('status', 'health', 'state', 'healthy'));
});

it('renders contributed KPIs with their trend against the previous period and a sparkline', function (): void {
    test()->actingAsAdmin();
    app()->bind('test.kpi', fn (): DashboardKpiContributor => new class implements DashboardKpiContributor
    {
        public function kpis(Authenticatable $actor, ?int $siteId): array
        {
            return [
                new DashboardKpiData('orders', 'Orders', '112', 112, 100, 'the previous 30 days', [3, 4, 2, 5]),
                new DashboardKpiData('refunds', 'Refunds', '9', 9, 6, 'the previous 30 days', [], higherIsBetter: false),
            ];
        }
    });
    app()->tag(['test.kpi'], DashboardKpiContributor::TAG);

    Livewire::test(DashboardKpisFilamentWidget::class)
        ->tap(statusStripCard('kpi', 'orders', 'trend', 'good'))
        ->assertSee('12% up on the previous 30 days')
        ->assertSeeHtml('statsOverviewStatChart(')
        ->tap(statusStripCard('kpi', 'refunds', 'trend', 'bad'))
        ->assertSee('50% up on the previous 30 days')
        ->assertSee(__('capell-admin::dashboard.kpis.caption'));
});

it('renders no KPI row when no package contributes a figure', function (): void {
    test()->actingAsAdmin();

    Livewire::test(DashboardKpisFilamentWidget::class)
        ->assertOk()
        ->assertDontSee(__('capell-admin::dashboard.kpis.heading'));
});

it('rechecks authority for alerts and KPIs after the actors role is removed', function (): void {
    test()->actingAsAdmin();
    statusStripHealth(failing: 2);
    $actor = test()->authenticatedUser();

    app()->bind('test.restricted-kpi', fn (): DashboardKpiContributor => new class implements DashboardKpiContributor
    {
        #[Override]
        public function kpis(Authenticatable $actor, ?int $siteId): array
        {
            return $actor instanceof Authorizable && $actor->can('View:SiteHealthPage')
                ? [new DashboardKpiData('restricted', 'Restricted total', '12', 12, 10, 'the previous 30 days')]
                : [];
        }
    });
    app()->tag(['test.restricted-kpi'], DashboardKpiContributor::TAG);

    expect(array_column(BuildDashboardAlertsAction::run($actor, null), 'key'))->toContain('health')
        ->and(array_column(BuildDashboardKpisAction::run($actor, null), 'key'))->toContain('restricted');

    $actor->removeRole('super_admin');

    expect(array_column(BuildDashboardAlertsAction::run($actor, null), 'key'))->not->toContain('health')
        ->and(BuildDashboardKpisAction::run($actor, null))->toBe([]);
});
