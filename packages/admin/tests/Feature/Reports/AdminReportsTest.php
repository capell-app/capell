<?php

declare(strict_types=1);

use Capell\Admin\Actions\Reports\BuildPackageReadinessReportAction;
use Capell\Admin\Actions\Reports\BuildPublicRenderSafetyReportAction;
use Capell\Admin\Actions\Reports\BuildReportVisibilityFormStateAction;
use Capell\Admin\Actions\Reports\NormalizeReportVisibilitySettingsAction;
use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ReportHomeEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\Reports\PackageReadinessReport;
use Capell\Admin\Filament\Pages\Reports\PublicRenderSafetyReport;
use Capell\Admin\Filament\Pages\Reports\PublishingReadinessReport;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\Admin\Tests\Fixtures\Autoload\CustomReportPageForRegistry;
use Capell\Admin\Tests\Fixtures\Autoload\MissingReportPageForTest;
use Capell\Admin\Tests\Fixtures\Autoload\PlainReportPageForTest;
use Capell\Core\Models\PublicRenderContractEvent;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)
    ->group('admin', 'reports');

beforeEach(function (): void {
    Permission::findOrCreate('View:SettingsPage', 'web');
    Permission::findOrCreate('View:PublicRenderSafetyReport', 'web');
    Role::findOrCreate('editor', 'web');
});

it('registers installed core report metadata and page classes', function (): void {
    $reports = CapellAdmin::getReports();
    $coreReportKeys = [
        'core.accessibility_readiness',
        'core.publishing_readiness',
        'core.demo_install_health',
        'core.package_readiness',
        'core.public_render_safety',
    ];
    $corePages = [
        ...array_column(PageEnum::cases(), 'value'),
        ...array_column(array_intersect_key($reports, array_flip($coreReportKeys)), 'pageClass'),
    ];
    $coreWidgets = array_column(FilamentWidgetEnum::cases(), 'value');
    $adminSurfaces = CapellAdmin::getAdminSurfaceRegistry();

    expect(array_values(array_intersect(array_keys($reports), $coreReportKeys)))->toEqualCanonicalizing($coreReportKeys)
        ->and($reports['core.public_render_safety']->pageClass)->toBe(PublicRenderSafetyReport::class)
        ->and($reports['core.package_readiness']->pageClass)->toBe(PackageReadinessReport::class)
        ->and(array_values(array_intersect($adminSurfaces->pages(), $corePages)))->toEqualCanonicalizing($corePages)
        ->and(array_values(array_intersect($adminSurfaces->resources(), array_column(ResourceEnum::cases(), 'value'))))->toBe(array_column(ResourceEnum::cases(), 'value'))
        ->and(array_values(array_intersect($adminSurfaces->widgets(), $coreWidgets)))->toBe($coreWidgets);
});

it('shows report visibility as one report-by-role matrix in admin settings', function (): void {
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $roleNames = array_column(BuildReportVisibilityFormStateAction::roles(), 'name');

    $component = Livewire::test(SettingsPage::class)
        ->assertSuccessful()
        ->assertSee('Public render safety')
        ->assertSee('Editor');

    $state = $component->get('data.admin.report_visibility');
    $publicRenderSafety = collect($state)->firstWhere('report_key', 'core.public_render_safety');

    expect($roleNames)->toContain('editor')
        ->and($publicRenderSafety)->not->toBeNull()
        ->and($publicRenderSafety['roles'])->toHaveCount(count($roleNames));
});

it('builds one matrix row per report with a box per role from persisted settings', function (): void {
    Role::findOrCreate('content_admin', 'web');

    $settings = AdminSettings::instance();
    $settings->enabled_reports_by_role = [
        'content_admin' => [
            'core.public_render_safety' => false,
        ],
    ];

    $roles = BuildReportVisibilityFormStateAction::roles();
    $contentAdminIndex = array_search('content_admin', array_column($roles, 'name'), true);
    $editorIndex = array_search('editor', array_column($roles, 'name'), true);
    throw_if($contentAdminIndex === false || $editorIndex === false, RuntimeException::class, 'Expected both roles to exist.');

    $state = BuildReportVisibilityFormStateAction::run($settings);
    $publicRenderSafety = collect($state)->firstWhere('report_key', 'core.public_render_safety');

    expect($roles[$contentAdminIndex]['label'])->toBe('Content Admin')
        ->and($publicRenderSafety)->not->toBeNull()
        ->and($publicRenderSafety['report_label'])->toBe('Public render safety')
        ->and($publicRenderSafety['report_description'])->toBe(__('capell-admin::reports.public_render_safety_description'))
        ->and($publicRenderSafety['roles'][$contentAdminIndex])->toBeFalse()
        ->and($publicRenderSafety['roles'][$editorIndex])->toBeTrue();
});

it('normalizes the report-by-role matrix defensively', function (): void {
    $settings = NormalizeReportVisibilitySettingsAction::run([
        ['report_key' => 'core.public_render_safety', 'roles' => [0 => false, 1 => true]],
        ['report_key' => 'core.package_readiness', 'roles' => [1 => true]],
        ['report_key' => 'missing.report', 'roles' => [0 => true, 1 => true]],
        ['report_key' => '', 'roles' => [0 => true]],
        ['report_key' => 'core.publishing_readiness', 'roles' => 'not-a-role-list'],
        'not-a-report-row',
    ], ['editor', 'super_admin']);

    expect($settings)->toBe([
        'editor' => [
            'core.public_render_safety' => false,
            'core.package_readiness' => false,
            'core.publishing_readiness' => false,
        ],
        'super_admin' => [
            'core.public_render_safety' => true,
            'core.package_readiness' => true,
            'core.publishing_readiness' => false,
        ],
    ]);
});

it('saves a report unticked for one role from the matrix using stable report keys', function (): void {
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $roleNames = array_column(BuildReportVisibilityFormStateAction::roles(), 'name');
    $editorIndex = array_search('editor', $roleNames, true);

    $component = Livewire::test(SettingsPage::class)
        ->assertSuccessful();

    $state = $component->get('data.admin.report_visibility');
    expect($state)->toBeArray();

    foreach ($state as $rowIndex => $row) {
        if (($row['report_key'] ?? null) === 'core.public_render_safety') {
            $state[$rowIndex]['roles'][$editorIndex] = false;
        }
    }

    $component
        ->fillForm([
            'admin' => [
                'report_visibility' => $state,
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $saved = decodedSettingPayload('admin', 'enabled_reports_by_role');

    expect($saved['editor'])->toEqual([
        'core.accessibility_readiness' => true,
        'core.publishing_readiness' => true,
        'core.demo_install_health' => true,
        'core.package_readiness' => true,
        'core.public_render_safety' => false,
    ])
        ->and($saved['super_admin']['core.public_render_safety'])->toBeTrue();

    // Reopening the page shows the saved matrix: the editor's box for that report stays unticked.
    $reopened = collect(Livewire::test(SettingsPage::class)->get('data.admin.report_visibility'))
        ->firstWhere('report_key', 'core.public_render_safety');

    expect($reopened['roles'][$editorIndex])->toBeFalse();
});

it('lists reports on the Reports page by default for eligible users', function (): void {
    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo('View:PublicRenderSafetyReport');

    expect(PublicRenderSafetyReport::isListedForCurrentUser())->toBeTrue()
        ->and(PublicRenderSafetyReport::shouldRegisterNavigation())->toBeFalse();
});

it('leaves a disabled role report off the Reports page without blocking direct access', function (): void {
    $settings = AdminSettings::instance();
    $settings->enabled_reports_by_role = [
        'editor' => [
            'core.public_render_safety' => false,
        ],
    ];
    $settings->save();

    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo('View:PublicRenderSafetyReport');

    expect(PublicRenderSafetyReport::isListedForCurrentUser())->toBeFalse()
        ->and(PublicRenderSafetyReport::canAccess())->toBeTrue();
});

it('keeps shield page permissions isolated between registered report pages', function (): void {
    Permission::findOrCreate('View:PublishingReadinessReport', 'web');

    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo('View:PublishingReadinessReport');

    expect(PublishingReadinessReport::canAccess())->toBeTrue()
        ->and(PublicRenderSafetyReport::canAccess())->toBeFalse();

    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo('View:PublicRenderSafetyReport');

    expect(PublicRenderSafetyReport::canAccess())->toBeTrue()
        ->and(PublishingReadinessReport::canAccess())->toBeFalse();
});

it('keeps report page permissions isolated after mounting another report page', function (): void {
    Permission::findOrCreate('View:PublishingReadinessReport', 'web');

    test()->actingAsAdmin();

    Livewire::test(PublishingReadinessReport::class)
        ->assertSuccessful();

    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo('View:PublicRenderSafetyReport');

    expect(PublicRenderSafetyReport::canAccess())->toBeTrue();
});

it('omits disabled reports from built navigation groups only', function (): void {
    $settings = AdminSettings::instance();
    $settings->enabled_reports_by_role = [
        'editor' => [
            'core.public_render_safety' => false,
        ],
    ];
    $settings->save();

    test()->actingAsRole('editor');
    test()->authenticatedUser()->givePermissionTo('View:PublicRenderSafetyReport');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::bootCurrentPanel();
    Filament::setServingStatus();

    $reportsNavigationGroup = collect(Filament::getNavigation())
        ->first(fn (NavigationGroup $group): bool => $group->getLabel() === __('capell-admin::navigation.group_reports'));

    if ($reportsNavigationGroup instanceof NavigationGroup) {
        expect(collect($reportsNavigationGroup->getItems())->map->getLabel()->all())
            ->not->toContain(PublicRenderSafetyReport::getNavigationLabel());
    } else {
        expect($reportsNavigationGroup)->toBeNull();
    }
});

it('lets an extension bridge register a custom report page for settings and navigation', function (): void {
    resolve(AdminBridgeRegistrar::class)->report(new ReportDefinitionData(
        key: 'test.custom_report',
        label: 'Custom Report',
        description: 'Custom extension report.',
        package: 'capell-app/test-extension',
        category: 'Extension',
        pageClass: CustomReportPageForRegistry::class,
        navigationSort: 5,
    ));

    $settingsState = BuildReportVisibilityFormStateAction::run(AdminSettings::instance());

    expect(CapellAdmin::getReport('test.custom_report')?->pageClass)->toBe(CustomReportPageForRegistry::class)
        ->and(CapellAdmin::getAdminSurfaceRegistry()->pages())->toContain(CustomReportPageForRegistry::class)
        ->and(collect($settingsState)->pluck('report_key')->all())
        ->toContain('test.custom_report');
});

it('resolves report page metadata and dispatches object actions', function (): void {
    CapellAdmin::registerReport(new ReportDefinitionData(
        key: 'test.plain_report',
        label: 'Plain Report',
        description: 'Plain report description.',
        package: 'capell-app/test-extension',
        category: 'Extension',
        pageClass: PlainReportPageForTest::class,
        defaultEnabled: false,
        navigationSort: 7,
    ));

    $page = resolve(PlainReportPageForTest::class);
    $snapshot = $page->reportSnapshot();

    expect(PlainReportPageForTest::getNavigationLabel())->toBe('Plain Report')
        ->and(PlainReportPageForTest::getNavigationGroup())->toBe(NavigationGroupEnum::Reports)
        ->and(PlainReportPageForTest::getNavigationSort())->toBe(7)
        ->and(PlainReportPageForTest::shouldRegisterNavigation())->toBeFalse()
        ->and($page->getTitle())->toBe('Plain Report')
        ->and($page->getSubheading())->toBe('Plain report description.')
        ->and($snapshot->key)->toBe('test.plain_report')
        ->and($snapshot->isEmpty())->toBeFalse()
        ->and($snapshot->metrics[0]->label)->toBe('Open findings')
        ->and($snapshot->metrics[0]->value)->toBe(3)
        ->and($snapshot->metrics[0]->description)->toBe('Outstanding report findings.');
});

it('falls back safely when a report page has no registered definition', function (): void {
    $page = resolve(MissingReportPageForTest::class);

    expect(MissingReportPageForTest::getReportDefinition())->toBeNull()
        ->and(MissingReportPageForTest::getNavigationLabel())->toBe('Missing Report')
        ->and(MissingReportPageForTest::getNavigationSort())->toBeNull()
        ->and(MissingReportPageForTest::shouldRegisterNavigation())->toBeFalse()
        ->and(MissingReportPageForTest::isHiddenFromNavigationForCurrentUserRole())->toBeTrue()
        ->and($page->getSubheading())->toBeNull();
});

it('dispatches AsObject report actions from report pages', function (): void {
    $snapshot = resolve(PublicRenderSafetyReport::class)->reportSnapshot();

    expect($snapshot->key)->toBe('core.public_render_safety')
        ->and($snapshot->metrics)->not->toBeEmpty()
        ->and($snapshot->emptyState)->not->toBe('');
});

it('builds public render safety report metrics from recorded contract events', function (): void {
    test()->actingAsAdmin();
    PublicRenderContractEvent::query()->create([
        'result' => 'failed',
        'reason' => 'Public HTML contains a Capell internal marker.',
        'matched_marker' => 'frontendContextToken',
        'page_id' => 123,
    ]);

    $snapshot = BuildPublicRenderSafetyReportAction::run();
    $metrics = collect($snapshot->metrics)->pluck('value', 'label');

    expect($snapshot->key)->toBe('core.public_render_safety')
        ->and($metrics[__('capell-admin::reports.public_render_safety_metric_events')])->toBe(1)
        ->and($metrics[__('capell-admin::reports.public_render_safety_metric_failures')])->toBe(1)
        ->and($snapshot->findings)->toHaveCount(1)
        ->and($snapshot->findings[0]->recordLabel)->toContain('page #123');
});

it('builds package readiness scorecard metrics from registered manifests', function (): void {
    $snapshot = BuildPackageReadinessReportAction::run();
    $metrics = collect($snapshot->metrics)->pluck('value', 'label');

    expect($snapshot->key)->toBe('core.package_readiness')
        ->and($metrics[__('capell-admin::reports.package_readiness_metric_packages_checked')])->toBeGreaterThan(0);
});

it('treats frontend packages as render-safe until an attributed public render failure is recorded', function (): void {
    test()->actingAsAdmin();
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/frontend-package',
        surfaces: ['frontend'],
        overrides: [
            'contributes' => [
                [
                    'type' => 'asset',
                    'class' => null,
                    'surface' => 'frontend',
                ],
            ],
            'performance' => [
                'cacheSafety' => [
                    'cacheable' => true,
                    'sensitiveOutput' => false,
                ],
            ],
        ],
    ));

    $registry = new CapellPackageRegistry;
    $registry->fill(['vendor/frontend-package' => $manifest]);

    app()->instance(CapellPackageRegistry::class, $registry);

    $snapshot = BuildPackageReadinessReportAction::run();

    expect(collect($snapshot->findings)->pluck('recordLabel')->all())
        ->not->toContain('vendor/frontend-package');

    PublicRenderContractEvent::query()->create([
        'result' => 'failed',
        'package_name' => 'vendor/frontend-package',
        'reason' => 'Public HTML contains a Capell internal marker.',
        'matched_marker' => 'frontendContextToken',
    ]);

    $snapshot = BuildPackageReadinessReportAction::run();
    $finding = collect($snapshot->findings)
        ->firstWhere('recordLabel', 'vendor/frontend-package');

    expect($finding)->not->toBeNull()
        ->and($finding->description)->toContain('frontendContextToken');
});

it('treats content widget contributions as frontend packages without surface metadata', function (): void {
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/content-widget',
        surfaces: ['admin'],
        overrides: [
            'contributes' => [[
                'type' => 'content-widget',
                'class' => 'Vendor\\ContentWidget\\Widgets\\HeroWidget',
            ]],
            'performance' => [
                'cacheSafety' => [
                    'cacheable' => true,
                    'sensitiveOutput' => false,
                ],
            ],
        ],
    ));

    $registry = new CapellPackageRegistry;
    $registry->fill(['vendor/content-widget' => $manifest]);

    app()->instance(CapellPackageRegistry::class, $registry);

    $snapshot = BuildPackageReadinessReportAction::run();
    $descriptions = collect($snapshot->findings)
        ->where('recordLabel', 'vendor/content-widget')
        ->pluck('description')
        ->all();

    expect($descriptions)->toContain(__('capell-admin::reports.package_readiness_frontend_assets_missing'));
});

it('reports structured readiness failures for invalid package metadata and dependencies', function (): void {
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/readiness-invalid',
        surfaces: ['frontend'],
        overrides: [
            'displayName' => '',
            'kind' => '',
            'version' => '',
            'database' => [
                'migrations' => true,
                'requiredTables' => ['capell_missing_readiness_table'],
            ],
            'settings' => ['Missing\\SettingsClass'],
            'commercial' => [
                'supportPolicy' => null,
            ],
            'marketplace' => [
                'summary' => null,
                'hidden' => false,
            ],
        ],
    ));

    $registry = new CapellPackageRegistry;
    $registry->fill([$manifest->name => $manifest]);

    app()->instance(CapellPackageRegistry::class, $registry);
    resolve(RuntimeSchemaState::class)->flush();

    $snapshot = BuildPackageReadinessReportAction::run();
    $finding = collect($snapshot->findings)
        ->where('recordLabel', $manifest->name);
    $metricValues = collect($snapshot->metrics)->pluck('value')->values();

    expect($finding)->not->toBeEmpty()
        ->and($snapshot->metrics)->toHaveCount(4)
        ->and($metricValues[0])->toBe(1)
        ->and($metricValues[1])->toBe(0)
        ->and($metricValues[2] + $metricValues[3])->toBeGreaterThan(0);
});

it('finds a package required table under its configured alias in the readiness report', function (): void {
    config()->set('capell.database.table_aliases.aliased_readiness', 'site_aliased_readiness');
    Schema::create('site_aliased_readiness', function (Blueprint $table): void {
        $table->id();
    });

    try {
        $manifest = CapellManifestData::fromArray(capellManifestV3Array(
            name: 'vendor/aliased-readiness',
            overrides: ['database' => ['migrations' => true, 'requiredTables' => ['aliased_readiness']]],
        ));

        $registry = new CapellPackageRegistry;
        $registry->fill([$manifest->name => $manifest]);
        app()->instance(CapellPackageRegistry::class, $registry);
        resolve(RuntimeSchemaState::class)->flush();

        $descriptions = collect(BuildPackageReadinessReportAction::run()->findings)
            ->where('recordLabel', 'vendor/aliased-readiness')
            ->pluck('description')
            ->implode(' ');

        expect($descriptions)->not->toContain('aliased_readiness');
    } finally {
        Schema::dropIfExists('site_aliased_readiness');
    }
});

it('gives every core report one home, so none needs a separate reports destination', function (): void {
    test()->actingAsAdmin();
    $keys = fn (ReportHomeEnum $home): array => array_map(fn (ReportDefinitionData $report): string => $report->key, CapellAdmin::getReportsForHome($home));

    expect($keys(ReportHomeEnum::Pages))->toEqualCanonicalizing(['core.accessibility_readiness', 'core.publishing_readiness'])
        ->and($keys(ReportHomeEnum::Health))->toContain('core.package_readiness', 'core.public_render_safety')
        ->and($keys(ReportHomeEnum::Health))->not->toContain('core.publishing_readiness')
        ->and($keys(ReportHomeEnum::Grow))->toBe([]);
});

it('opens the page reports from the Pages list', function (): void {
    test()->actingAsAdmin();

    Livewire::test(ListPages::class)
        ->assertActionExists('report_core_publishing_readiness')
        ->assertActionExists('report_core_accessibility_readiness')
        ->assertActionDoesNotExist('report_core_package_readiness');
});
