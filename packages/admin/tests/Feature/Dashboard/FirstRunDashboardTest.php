<?php

declare(strict_types=1);

use Capell\Admin\Actions\Dashboard\ResolveFirstRunStateAction;
use Capell\Admin\Actions\SyncDashboardFilamentWidgetSettingsAction;
use Capell\Admin\Contracts\Dashboard\DashboardAnalyticsDataProvider;
use Capell\Admin\Contracts\Dashboard\FirstRunTaskContributor;
use Capell\Admin\Data\Dashboard\DashboardScopePreferenceData;
use Capell\Admin\Enums\DashboardAnalyticsAvailabilityEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsInsightsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsOverviewFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsTrendFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\ListPagesFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\NeedsAttentionFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PageViewsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PopularPagesWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\RecentlyUpdatedWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\RisingPagesWidget;
use Capell\Admin\Support\UserMenu\UserMenuItemResolver;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\ContactFormFirstRunTaskContributor;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\EmptyAnalyticsDataProvider;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\FailingFirstRunTaskContributor;
use Capell\Admin\Tests\Feature\Dashboard\Fixtures\RecordedVisitsAnalyticsDataProvider;
use Capell\Core\Actions\FirstRun\RecordSitePublishedAction;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\FirstRun\SitePublicationMilestones;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class)->group('widget');

/** @return array{0: Site, 1: Page} */
function unpublishedDashboardSite(): array
{
    $site = Site::factory()->createOne();
    SiteDomain::query()->where('site_id', $site->id)->forceDelete();
    SiteDomain::factory()->site($site)->default()->createOne();
    $home = Page::factory()->home()->site($site)->createOne(['visible_from' => PublishSentinel::draftValue()]);

    return [$site, $home];
}

/** The marker Livewire writes into the page for each rendered component. */
function firstRunWidgetMarker(string $widget): string
{
    return trim(e(json_encode(['name' => resolve('livewire.factory')->resolveComponentName($widget)], JSON_THROW_ON_ERROR)), '{}');
}

/** Simulates the next request: request-scoped caches start empty again. */
function nextDashboardRequest(): void
{
    app()->forgetScopedInstances();
    app()->forgetInstance(UserMenuItemResolver::class);
}

/** Any statement that changes data, or locks a row to change it, fails, as it does on a read-only database. */
function refuseDashboardDatabaseWrites(): void
{
    DB::beforeExecuting(function (string $query): void {
        throw_if(
            preg_match('/^\s*(insert|update|delete|replace)\b|\bfor update\b/i', $query) === 1,
            RuntimeException::class,
            'The dashboard wrote to the database while rendering: ' . $query,
        );
    });
}

it('opens the dashboard on a database that refuses writes', function (bool $workFirst, bool $homeIsPublic): void {
    config()->set('capell-admin.dashboard.work_first.enabled', $workFirst);
    $this->actingAsAdmin();
    [$site, $home] = unpublishedDashboardSite();
    if ($homeIsPublic) {
        // Public with nothing to announce it, as when a scheduled time passes.
        $home->forceFill(['visible_from' => now()->subDay()])->saveQuietly();
    }

    nextDashboardRequest();
    refuseDashboardDatabaseWrites();

    $html = $this->get(CapellDashboard::getUrl())->assertOk()->getContent();

    // The public home page puts the site live for the reader, without recording it.
    expect(str_contains((string) $html, firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class)))->toBe(! $homeIsPublic)
        ->and(resolve(SitePublicationMilestones::class)->hasPublished($site->id))->toBeFalse();
})->with([
    'a live site with no go-live date' => [false, true],
    'a site still being set up' => [false, false],
    'the work-first dashboard, live site with no go-live date' => [true, true],
    'the work-first dashboard, site still being set up' => [true, false],
]);

it('opens a new site on the checklist, recent updates and what needs attention only', function (): void {
    $this->actingAsAdmin();
    unpublishedDashboardSite();

    $html = Livewire::test(CapellDashboard::class)
        ->assertOk()
        ->assertDontSee(__('capell-admin::dashboard.performance_heading'))
        ->assertDontSee(__('capell-admin::dashboard.region_additional'))
        ->assertDontSee(__('filament::components/loading-section.label'))
        ->html();

    foreach ([FirstRunChecklistFilamentWidget::class, RecentlyUpdatedWidget::class, NeedsAttentionFilamentWidget::class] as $shown) {
        expect($html)->toContain(firstRunWidgetMarker($shown));
    }

    foreach ([AnalyticsOverviewFilamentWidget::class, AnalyticsTrendFilamentWidget::class, AnalyticsInsightsFilamentWidget::class, ListPagesFilamentWidget::class] as $held) {
        expect($html)->not->toContain(firstRunWidgetMarker($held));
    }
});

it('renders the first-run panels with the page instead of as loading placeholders', function (string $widget): void {
    expect($widget::getDefaultProperties())->not->toHaveKey('lazy');
})->with([
    'checklist' => FirstRunChecklistFilamentWidget::class,
    'recently updated' => RecentlyUpdatedWidget::class,
    'needs attention' => NeedsAttentionFilamentWidget::class,
]);

it('hides the checklist only for the person who chose Hide', function (): void {
    $this->actingAsAdmin();
    $user = $this->authenticatedUser();
    unpublishedDashboardSite();
    $colleague = $this->createUserWithRole('super_admin');

    Livewire::test(FirstRunChecklistFilamentWidget::class)
        ->assertSee(__('capell-admin::dashboard.first_run_hide'))
        ->assertSee(__('capell-admin::dashboard.first_run_hide_help'))
        ->call('hide')
        ->assertNotified(__('capell-admin::dashboard.first_run_hidden_title'))
        ->assertRedirect();

    nextDashboardRequest();

    expect(resolve(AdminWorkspacePreferenceStore::class)->firstRunChecklistHidden($user->refresh()))->toBeTrue()
        ->and(FirstRunChecklistFilamentWidget::canView())->toBeFalse()
        ->and(FirstRunChecklistFilamentWidget::isFirstRun())->toBeTrue();

    $html = Livewire::test(CapellDashboard::class)->html();

    expect($html)->not->toContain(firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class))
        ->and($html)->toContain(e(__('capell-admin::dashboard.performance_heading')));

    $this->actingAs($colleague);
    nextDashboardRequest();

    expect(FirstRunChecklistFilamentWidget::canView())->toBeTrue();
});

it('offers the hidden checklist again under Help and brings it back from there', function (): void {
    $this->actingAsAdmin();
    unpublishedDashboardSite();
    $user = $this->authenticatedUser();

    expect(CapellAdmin::getUserMenuItems($user))->not->toHaveKey('first-run-checklist');

    resolve(AdminWorkspacePreferenceStore::class)->setFirstRunChecklistHidden($user, true);
    nextDashboardRequest();

    $item = CapellAdmin::getUserMenuItems($user)['first-run-checklist'] ?? null;
    throw_unless($item instanceof Action, LogicException::class, 'The Help item should be offered.');

    expect($item->getLabel())->toBe(__('capell-admin::dashboard.first_run_help_menu_item'))
        ->and($item->getUrl())->toContain(CapellDashboard::SHOW_FIRST_RUN_CHECKLIST_QUERY . '=1');

    nextDashboardRequest();

    Livewire::withQueryParams([CapellDashboard::SHOW_FIRST_RUN_CHECKLIST_QUERY => '1'])
        ->test(CapellDashboard::class)
        ->assertRedirect(CapellDashboard::getUrl());

    expect(resolve(AdminWorkspacePreferenceStore::class)->firstRunChecklistHidden($user->refresh()))->toBeFalse();

    nextDashboardRequest();

    expect(FirstRunChecklistFilamentWidget::canView())->toBeTrue()
        ->and(CapellAdmin::getUserMenuItems($user->refresh()))->not->toHaveKey('first-run-checklist');
});

it('decides the Help item from the saved choice and go-live dates without building the checklist', function (): void {
    $this->actingAsAdmin();
    unpublishedDashboardSite();
    $user = $this->authenticatedUser();
    app()->tag([ContactFormFirstRunTaskContributor::class], FirstRunTaskContributor::TAG);
    ContactFormFirstRunTaskContributor::$lastContext = null;
    resolve(AdminWorkspacePreferenceStore::class)->setFirstRunChecklistHidden($user, true);
    nextDashboardRequest();

    // Building the checklist always asks contributors for tasks, so an untouched contributor proves it was not built.
    expect(CapellAdmin::getUserMenuItems($user))->toHaveKey('first-run-checklist')
        ->and(ContactFormFirstRunTaskContributor::$lastContext)->toBeNull();

    ResolveFirstRunStateAction::run($user);

    expect(ContactFormFirstRunTaskContributor::$lastContext)->not->toBeNull();
});

it('does not offer the Help item once the site is live', function (): void {
    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();
    resolve(AdminWorkspacePreferenceStore::class)->setFirstRunChecklistHidden($this->authenticatedUser(), true);
    RecordSitePublishedAction::run($site->id);
    nextDashboardRequest();

    expect(CapellAdmin::getUserMenuItems(auth()->user()))->not->toHaveKey('first-run-checklist');
});

it('stays out of first run once the site has been published, even if the homepage is unpublished again', function (): void {
    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeTrue();

    RecordSitePublishedAction::run($site->id);
    nextDashboardRequest();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeFalse()
        ->and(FirstRunChecklistFilamentWidget::canView())->toBeFalse();
});

it('treats a home page that went public on its scheduled time as live, and keeps the site live once that is recorded', function (): void {
    $this->actingAsAdmin();
    [$site, $home] = unpublishedDashboardSite();
    $home->forceFill(['visible_from' => now()->addDay()])->saveQuietly();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeTrue();

    $this->travel(2)->days();
    nextDashboardRequest();

    // Reading the dashboard shows the site as live but leaves recording it to the schedule.
    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeFalse()
        ->and(resolve(SitePublicationMilestones::class)->hasPublished($site->id))->toBeFalse();

    expect(Artisan::call('capell:sites:record-published'))->toBe(0);
    $home->forceFill(['visible_from' => PublishSentinel::draftValue()])->saveQuietly();
    nextDashboardRequest();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeFalse();
});

it('records a home page made public by a direct save such as a form or an import', function (): void {
    $this->actingAsAdmin();
    [$site, $home] = unpublishedDashboardSite();
    $home->visible_from = CarbonImmutable::now()->subMinute();
    $home->save();
    nextDashboardRequest();

    expect(ResolveFirstRunStateAction::run(auth()->user())->isFirstRun)->toBeFalse()
        ->and(resolve(SitePublicationMilestones::class)->hasPublished($site->id))->toBeTrue();
});

it('keeps showing the checklist for an unpublished site when another site is already live', function (): void {
    $this->actingAsAdmin();
    $live = Site::factory()->createOne();
    Page::factory()->home()->site($live)->createOne(['visible_from' => now()->subMonth()]);
    [$draft, $draftHome] = unpublishedDashboardSite();
    app()->tag([ContactFormFirstRunTaskContributor::class], FirstRunTaskContributor::TAG);

    $state = ResolveFirstRunStateAction::run(auth()->user());

    expect($state->isFirstRun)->toBeTrue()
        ->and(ContactFormFirstRunTaskContributor::$lastContext?->siteId)->toBe($draft->id)
        ->and(ContactFormFirstRunTaskContributor::$lastContext?->homePageId)->toBe($draftHome->id)
        ->and($state->hasLiveSite)->toBeTrue();
});

it('follows the site the work-first dashboard is scoped to', function (): void {
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    $this->actingAsAdmin();
    $user = $this->authenticatedUser();
    $live = Site::factory()->createOne();
    Page::factory()->home()->site($live)->createOne(['visible_from' => now()->subMonth()]);
    [$draft] = unpublishedDashboardSite();
    $store = resolve(AdminWorkspacePreferenceStore::class);

    $store->saveDashboardScope($user, new DashboardScopePreferenceData($live->id, null));

    expect(ResolveFirstRunStateAction::run($user->refresh())->isFirstRun)->toBeFalse();

    $store->saveDashboardScope($user, new DashboardScopePreferenceData($draft->id, null));

    expect(ResolveFirstRunStateAction::run($user->refresh())->isFirstRun)->toBeTrue();
});

it('places recent updates only when the dashboard is configured with them', function (): void {
    $this->actingAsAdmin();
    unpublishedDashboardSite();
    $dashboard = new CapellDashboard;

    expect($dashboard->getWidgets())->toContain(RecentlyUpdatedWidget::class);

    $regions = new ReflectionMethod(CapellDashboard::class, 'firstRunRegions')->invoke($dashboard, [FirstRunChecklistFilamentWidget::class, NeedsAttentionFilamentWidget::class]);
    throw_unless(is_array($regions), LogicException::class);
    $classes = [];
    foreach ($regions as $region) {
        $classes = [...$classes, ...firstRunRegionClasses($region)];
    }

    expect($classes)->toContain(FirstRunChecklistFilamentWidget::class)
        ->and($classes)->toContain(NeedsAttentionFilamentWidget::class)
        ->and($classes)->not->toContain(RecentlyUpdatedWidget::class);
});

it('keeps recent updates on the work-first layout once the site is live', function (): void {
    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();

    expect(RecentlyUpdatedWidget::canView())->toBeTrue();

    RecordSitePublishedAction::run($site->id);
    nextDashboardRequest();

    expect(RecentlyUpdatedWidget::canView())->toBeFalse();

    config()->set('capell-admin.dashboard.work_first.enabled', true);

    expect(RecentlyUpdatedWidget::canView())->toBeTrue();
});

/** @return list<string> */
function firstRunRegionClasses(mixed $node): array
{
    if ($node instanceof Filament\Schemas\Components\Livewire) {
        return [$node->getComponent()];
    }

    if (! $node instanceof Component) {
        return [];
    }

    $children = $node->getDefaultChildComponents();
    $children = $children instanceof Schema ? $children->getComponents() : $children;

    $classes = [];
    foreach ($children as $child) {
        $classes = [...$classes, ...firstRunRegionClasses($child)];
    }

    return $classes;
}

it('adds package tasks before Publish your site and ignores keys already in use', function (): void {
    $this->actingAsAdmin();
    [$site, $home] = unpublishedDashboardSite();
    app()->tag([ContactFormFirstRunTaskContributor::class], FirstRunTaskContributor::TAG);

    $state = ResolveFirstRunStateAction::run(auth()->user());

    expect(array_map(static fn ($task): string => $task->key, $state->tasks))
        ->toBe(['site', 'homepage', 'logo', 'address', 'contact-form', 'publish'])
        ->and($state->tasks[2]->title)->toBe(__('capell-admin::dashboard.first_run_task_logo_title'))
        ->and(ContactFormFirstRunTaskContributor::$lastContext?->siteId)->toBe($site->id)
        ->and(ContactFormFirstRunTaskContributor::$lastContext?->homePageId)->toBe($home->id);

    Livewire::test(FirstRunChecklistFilamentWidget::class)
        ->assertSeeInOrder(['Check the contact form', __('capell-admin::dashboard.first_run_task_publish_title')])
        ->assertSee(__('capell-admin::dashboard.first_run_description', ['done' => 0, 'total' => 6]))
        ->assertDontSee('Check the contact form again');
});

it('reports a failing task contributor and still shows the checklist', function (): void {
    Exceptions::fake();
    $this->actingAsAdmin();
    unpublishedDashboardSite();
    app()->tag([FailingFirstRunTaskContributor::class, ContactFormFirstRunTaskContributor::class], FirstRunTaskContributor::TAG);

    $keys = array_map(static fn ($task): string => $task->key, ResolveFirstRunStateAction::run(auth()->user())->tasks);

    expect($keys)->toBe(['site', 'homepage', 'logo', 'address', 'contact-form', 'publish']);
    Exceptions::assertReported(RuntimeException::class);
});

it('leads the work-first dashboard a fresh install gets with the checklist until the site goes live', function (): void {
    // capell:install writes CAPELL_WORK_FIRST_DASHBOARD=true; read the config the way a fresh install does.
    $environment = Env::getRepository();
    $environment->set('CAPELL_WORK_FIRST_DASHBOARD', 'true');

    try {
        $adminConfig = require dirname(__DIR__, 3) . '/config/capell-admin.php';
        config()->set('capell-admin.dashboard.work_first.enabled', data_get($adminConfig, 'dashboard.work_first.enabled'));
    } finally {
        $environment->clear('CAPELL_WORK_FIRST_DASHBOARD');
    }

    expect(config('capell-admin.dashboard.work_first.enabled'))->toBeTrue();

    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();

    $html = $this->get(CapellDashboard::getUrl())->assertOk()->getContent();
    throw_unless(is_string($html), LogicException::class);
    $checklistAt = strpos($html, firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class));
    $workFirstAt = array_filter(array_map(
        static fn (string $widget): int|false => strpos($html, firstRunWidgetMarker($widget)),
        new ReflectionMethod(CapellDashboard::class, 'defaultWorkFirstWidgets')->invoke(new CapellDashboard),
    ), is_int(...));

    throw_if($workFirstAt === [], LogicException::class, 'The work-first widgets should render.');

    expect($checklistAt)->toBeInt()
        ->and($checklistAt)->toBeLessThan(min($workFirstAt))
        ->and($html)->toContain(e(__('capell-admin::dashboard.first_run_hide_help')));

    RecordSitePublishedAction::run($site->id);
    nextDashboardRequest();

    expect($this->get(CapellDashboard::getUrl())->assertOk()->getContent())
        ->not->toContain(firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class));
});

it('keeps a live install on its normal dashboard when a second site is still being set up', function (): void {
    $this->actingAsAdmin();
    $live = Site::factory()->createOne(['name' => 'Main brand']);
    Page::factory()->home()->site($live)->createOne(['visible_from' => now()->subMonth()]);
    RecordSitePublishedAction::run($live->id);
    [$draft] = unpublishedDashboardSite();
    $draft->forceFill(['name' => 'Client launch'])->saveQuietly();
    app()->singleton(DashboardAnalyticsDataProvider::class, RecordedVisitsAnalyticsDataProvider::class);

    $state = ResolveFirstRunStateAction::run(auth()->user());

    expect($state->isFirstRun)->toBeTrue()
        ->and($state->hasLiveSite)->toBeTrue()
        ->and($state->replacesDashboard())->toBeFalse()
        // With more than one site the list says which one it is about.
        ->and($state->siteName)->toBe('Client launch');

    $html = Livewire::test(CapellDashboard::class)
        ->assertOk()
        ->assertSee(__('capell-admin::dashboard.performance_heading'))
        ->assertSee(__('capell-admin::dashboard.first_run_heading_site', ['site' => 'Client launch']))
        ->html();

    expect($html)->toContain(firstRunWidgetMarker(AnalyticsOverviewFilamentWidget::class))
        ->and($html)->toContain(firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class))
        // The list leads the page.
        ->and((int) strpos($html, firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class)))->toBeLessThan((int) strpos($html, firstRunWidgetMarker(AnalyticsOverviewFilamentWidget::class)));
});

it('names no site in the checklist heading when the person has only one', function (): void {
    $this->actingAsAdmin();
    unpublishedDashboardSite();

    $state = ResolveFirstRunStateAction::run(auth()->user());

    expect($state->siteName)->toBeNull()
        ->and($state->replacesDashboard())->toBeTrue();
});

function workFirstFreshInstall(): void
{
    config()->set('capell-admin.dashboard.work_first.enabled', true);
    SyncDashboardFilamentWidgetSettingsAction::run();
}

it('holds the work-first visit panels back while the site is being set up', function (): void {
    workFirstFreshInstall();
    $this->actingAsAdmin();
    unpublishedDashboardSite();
    app()->singleton(DashboardAnalyticsDataProvider::class, RecordedVisitsAnalyticsDataProvider::class);

    $html = Livewire::test(CapellDashboard::class)->assertOk()->html();

    expect($html)->toContain(firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class));

    foreach ([PageViewsWidget::class, PopularPagesWidget::class, RisingPagesWidget::class] as $visitPanel) {
        expect($html)->not->toContain(firstRunWidgetMarker($visitPanel));
    }
});

it('draws the traffic chart after go-live before any visit is recorded, and holds the other visit panels back until one is', function (): void {
    workFirstFreshInstall();
    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();
    RecordSitePublishedAction::run($site->id);
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider(DashboardAnalyticsAvailabilityEnum::Available, collecting: true));
    nextDashboardRequest();

    $html = Livewire::test(CapellDashboard::class)->assertOk()->html();

    expect($html)->toContain(firstRunWidgetMarker(DashboardTrafficChart::class));

    foreach ([PageViewsWidget::class, PopularPagesWidget::class, RisingPagesWidget::class] as $visitPanel) {
        expect($html)->not->toContain(firstRunWidgetMarker($visitPanel));
    }

    ActivityBucket::query()->create(['site_id' => $site->id, 'language' => $site->language->code, 'subject_type' => ActivityBucketSubjectEnum::PageView, 'subject_key' => 'native-chart-fixture', 'bucket_started_at' => CarbonImmutable::yesterday('UTC')->addHour(), 'count' => 3]);
    app()->singleton(DashboardAnalyticsDataProvider::class, RecordedVisitsAnalyticsDataProvider::class);
    app()->forgetInstance(DashboardAnalyticsDataProvider::class);
    nextDashboardRequest();

    $html = Livewire::test(CapellDashboard::class)->assertOk()->assertDontSee(__('capell-admin::dashboard.analytics_no_visits_yet'))->html();

    expect($html)->toContain(firstRunWidgetMarker(DashboardTrafficChart::class));
});

it('keeps the period filter above the traffic chart when analytics is connected but nothing is recorded, so a longer period can be chosen', function (): void {
    workFirstFreshInstall();
    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();
    RecordSitePublishedAction::run($site->id);
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider(DashboardAnalyticsAvailabilityEnum::Available, collecting: true));
    nextDashboardRequest();

    $html = Livewire::test(CapellDashboard::class)->assertOk()->html();
    $period = strpos($html, (string) __('capell-admin::dashboard.work_first_analytics_period'));
    $chart = strpos($html, firstRunWidgetMarker(DashboardTrafficChart::class));

    expect($period)->toBeInt()->and($chart)->toBeInt()
        ->and($period < $chart)->toBeTrue('Expected the period, then the traffic chart');
});

it('puts the period filter directly above the visit panels, after the work panels', function (): void {
    workFirstFreshInstall();
    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();
    RecordSitePublishedAction::run($site->id);
    ActivityBucket::query()->create(['site_id' => $site->id, 'language' => $site->language->code, 'subject_type' => ActivityBucketSubjectEnum::PageView, 'subject_key' => 'native-chart-fixture', 'bucket_started_at' => CarbonImmutable::yesterday('UTC')->addHour(), 'count' => 3]);
    app()->singleton(DashboardAnalyticsDataProvider::class, RecordedVisitsAnalyticsDataProvider::class);
    nextDashboardRequest();

    $html = Livewire::test(CapellDashboard::class)->assertOk()->html();
    $period = strpos($html, (string) __('capell-admin::dashboard.work_first_analytics_period'));

    $recent = strpos($html, firstRunWidgetMarker(DashboardRecentChangesTable::class));
    $visits = strpos($html, firstRunWidgetMarker(DashboardTrafficChart::class));

    expect($period)->toBeInt()->and($recent)->toBeInt()->and($visits)->toBeInt()
        ->and($recent < $period && $period < $visits)->toBeTrue('Expected recent changes, then the period, then the visit panels');
});

it('keeps a saved page views panel under its period without a false no-visits notice', function (): void {
    workFirstFreshInstall();
    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();
    RecordSitePublishedAction::run($site->id);
    app()->singleton(DashboardAnalyticsDataProvider::class, RecordedVisitsAnalyticsDataProvider::class);
    resolve(AdminWorkspacePreferenceStore::class)->saveDashboardPreferences($this->authenticatedUser(), true, [PageViewsWidget::class], [], []);
    nextDashboardRequest();

    $html = Livewire::test(CapellDashboard::class)->assertOk()
        ->assertDontSee(__('capell-admin::dashboard.analytics_no_visits_yet'))->html();
    $period = strpos($html, (string) __('capell-admin::dashboard.work_first_analytics_period'));
    $views = strpos($html, firstRunWidgetMarker(PageViewsWidget::class));

    expect($period)->toBeInt()->and($views)->toBeInt()
        ->and($period < $views)->toBeTrue('The saved page views panel follows its period control');
});

it('leaves the filters out when nothing on the dashboard could change', function (DashboardAnalyticsAvailabilityEnum $availability): void {
    workFirstFreshInstall();
    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();
    SiteDomain::query()->where('site_id', $site->id)->update(['language_id' => $site->language_id]);
    RecordSitePublishedAction::run($site->id);
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider($availability));
    nextDashboardRequest();

    // One site and one language leave no choice to make, and no visit figures use the period.
    Livewire::test(CapellDashboard::class)
        ->assertOk()
        ->assertDontSee(__('capell-admin::dashboard.filters_hint'))
        ->assertDontSee(__('capell-admin::dashboard.work_first_analytics_period'));
})->with([
    'analytics not set up' => DashboardAnalyticsAvailabilityEnum::NotConfigured,
    'analytics could not load' => DashboardAnalyticsAvailabilityEnum::Unavailable,
]);

it('keeps the filter bar for a language choice even when no period applies', function (): void {
    workFirstFreshInstall();
    $this->actingAsAdmin();
    [$site] = unpublishedDashboardSite();
    RecordSitePublishedAction::run($site->id);
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider(DashboardAnalyticsAvailabilityEnum::NotConfigured));
    nextDashboardRequest();

    // The unpublished site has two languages, so the language filter stays and the hint introduces it.
    Livewire::test(CapellDashboard::class)
        ->assertOk()
        ->assertSee(__('capell-admin::dashboard.filters_hint'))
        ->assertSee(__('capell-admin::dashboard.filter_all_languages'))
        ->assertDontSee(__('capell-admin::dashboard.work_first_analytics_period'));
});

it('does not keep scoping the dashboard by a site filter it no longer offers', function (): void {
    workFirstFreshInstall();
    $this->actingAsAdmin();
    $user = $this->authenticatedUser();
    unpublishedDashboardSite();
    // The saved scope names a site the person can no longer reach.
    resolve(AdminWorkspacePreferenceStore::class)->saveDashboardScope($user, new DashboardScopePreferenceData(999_999, null));
    nextDashboardRequest();

    Livewire::test(CapellDashboard::class)
        ->assertOk()
        ->assertSet('filters.site_id', null)
        ->assertDontSee(__('capell-admin::dashboard.filter_all_sites'));
});

it('offers the site filter when the person can reach more than one site', function (): void {
    workFirstFreshInstall();
    $this->actingAsAdmin();
    unpublishedDashboardSite();
    Site::factory()->createOne();
    nextDashboardRequest();

    Livewire::test(CapellDashboard::class)
        ->assertOk()
        ->assertSee(__('capell-admin::dashboard.filters_hint'))
        ->assertSee(__('capell-admin::dashboard.filter_all_sites'));
});

it('leaves out the period filter when the person is not allowed to see the visit panels', function (): void {
    workFirstFreshInstall();
    // An assigned-sites editor without the analytics role: the visit panels stay in the layout but are not viewable.
    [$site] = unpublishedDashboardSite();
    SiteDomain::query()->where('site_id', $site->id)->update(['language_id' => $site->language_id]);
    RecordSitePublishedAction::run($site->id);
    $actor = test()->createUser();
    $actor->assignedSiteIds = collect([$site->id]);
    Permission::findOrCreate('ViewAny:Page', 'web');
    $actor->givePermissionTo('ViewAny:Page');
    test()->actingAs($actor);
    app()->instance(DashboardAnalyticsDataProvider::class, new EmptyAnalyticsDataProvider(DashboardAnalyticsAvailabilityEnum::Available));
    nextDashboardRequest();

    expect(PageViewsWidget::canView())->toBeFalse();

    Livewire::test(CapellDashboard::class)
        ->assertOk()
        ->assertDontSee(__('capell-admin::dashboard.work_first_analytics_period'))
        ->assertDontSee(__('capell-admin::dashboard.filters_hint'));
});

it('returns a person who hides the checklist to the normal dashboard, and the restore brings the setup layout back', function (): void {
    $this->actingAsAdmin();
    $user = $this->authenticatedUser();
    $colleague = $this->createUserWithRole('super_admin');
    // Published but kept out of search engines: never counted as live, as for an intranet or staging site.
    [$site, $home] = unpublishedDashboardSite();
    $home->forceFill(['visible_from' => now()->subMonth(), 'meta' => ['noindex' => true]])->saveQuietly();
    app()->singleton(DashboardAnalyticsDataProvider::class, RecordedVisitsAnalyticsDataProvider::class);
    nextDashboardRequest();

    expect(resolve(SitePublicationMilestones::class)->hasPublished($site->id))->toBeFalse();

    $html = Livewire::test(CapellDashboard::class)->assertOk()->assertDontSee(__('capell-admin::dashboard.performance_heading'))->html();

    expect($html)->toContain(firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class))
        ->and($html)->not->toContain(firstRunWidgetMarker(AnalyticsOverviewFilamentWidget::class));

    resolve(AdminWorkspacePreferenceStore::class)->setFirstRunChecklistHidden($user, true);
    nextDashboardRequest();

    $html = Livewire::test(CapellDashboard::class)->assertOk()->assertSee(__('capell-admin::dashboard.performance_heading'))->html();

    expect($html)->not->toContain(firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class))
        ->and($html)->toContain(firstRunWidgetMarker(AnalyticsOverviewFilamentWidget::class))
        ->and($html)->toContain('wire:model.live');

    // Another person who has not hidden the list is unaffected.
    $this->actingAs($colleague);
    nextDashboardRequest();

    $html = Livewire::test(CapellDashboard::class)->assertOk()->assertDontSee(__('capell-admin::dashboard.performance_heading'))->html();

    expect($html)->toContain(firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class));

    $this->actingAs($user->refresh());
    nextDashboardRequest();

    Livewire::withQueryParams([CapellDashboard::SHOW_FIRST_RUN_CHECKLIST_QUERY => '1'])
        ->test(CapellDashboard::class)
        ->assertRedirect(CapellDashboard::getUrl());
    nextDashboardRequest();

    // The redirect drops the flag, so the next visit is the plain dashboard address.
    $html = Livewire::withQueryParams([])->test(CapellDashboard::class)->assertOk()->assertDontSee(__('capell-admin::dashboard.performance_heading'))->html();

    expect($html)->toContain(firstRunWidgetMarker(FirstRunChecklistFilamentWidget::class))
        ->and($html)->not->toContain(firstRunWidgetMarker(AnalyticsOverviewFilamentWidget::class));
});
