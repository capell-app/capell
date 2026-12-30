<?php

declare(strict_types=1);

use Capell\Admin\Actions\Extensions\PrepareInstalledExtensionReloadAction;
use Capell\Admin\Actions\Extensions\ResolveExtensionAdminLinksAction;
use Capell\Admin\Actions\Extensions\RunPendingMigrationsAction;
use Capell\Admin\Actions\ListExtensionManagementEntriesAction;
use Capell\Admin\Contracts\Extenders\ExtensionsPageExtender;
use Capell\Admin\Contracts\Extensions\ExtensionCatalogueMetadataProvider;
use Capell\Admin\Contracts\Extensions\ExtensionRemovalCoordinator;
use Capell\Admin\Data\AdminZoneContextData;
use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Data\Extensions\ExtensionCatalogueMetadataData;
use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\Extensions\Tables\Actions\FixMissingTablesAction;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\Reports\ReportsPage;
use Capell\Admin\Filament\Pages\SecurityPage;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Pages\SiteAdminMetricsPage;
use Capell\Admin\Filament\Pages\TranslationBoardPage;
use Capell\Admin\Filament\Pages\UpgradePage;
use Capell\Admin\Filament\Resources\Roles\RoleResource;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionActionsFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionHealthFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionStatsOverviewFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\InstalledExtensionsFilamentWidget;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Extensions\ExtensionPageRegistry;
use Capell\Admin\Support\Extensions\InRequestExtensionRemovalCoordinator;
use Capell\Admin\Support\Navigation\ExtensionPageMenu;
use Capell\Admin\Tests\Fixtures\Autoload\AbstractPackageSettingsPageTestSchema;
use Capell\Admin\Tests\Fixtures\Autoload\AbstractPackageSettingsPageTestSettings;
use Capell\Admin\Tests\Fixtures\Autoload\TestDashboardFilamentWidgetForRegistrar;
use Capell\Admin\Tests\Fixtures\ClusterPackage\src\Filament\Pages\FixtureClusteredPage;
use Capell\Admin\Tests\Fixtures\ClusterPackage\src\Filament\Pages\FixtureInheritingClusteredPage;
use Capell\Admin\Tests\Fixtures\Extensions\FakeExtensionCatalogueMetadataProvider;
use Capell\Admin\Tests\Fixtures\Metrics\SiteAdminMetricsTestCollector;
use Capell\Core\Actions\DisablePackageAction;
use Capell\Core\Actions\EnablePackageAction;
use Capell\Core\Actions\Extensions\PutExtensionFilesInPlaceAction;
use Capell\Core\Actions\RemovePackageAction;
use Capell\Core\Actions\Scaffolding\ScaffoldPackageAction;
use Capell\Core\Contracts\SettingsContract;
use Capell\Core\Data\Scaffolding\PackageScaffoldInputData;
use Capell\Core\Enums\ExtensionHealthAlertCategory;
use Capell\Core\Enums\ExtensionHealthAlertSeverity;
use Capell\Core\Enums\ExtensionProviderRecoveryStateEnum;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\PackageScaffoldProfile;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\ExtensionHealthAlert;
use Capell\Core\Support\Extensions\ExtensionPosition;
use Capell\Core\Support\Extensions\InstalledExtensionRepository;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Marketplace\MarketplaceAssetUrl;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Settings\SettingsGroupMetadata;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Core\Tests\Support\UninstallPackageActionDataDeleter;
use Capell\Tests\Fixtures\Filament\Pages\ExampleExtensionPage;
use Capell\Tests\Fixtures\Filament\Pages\PlainRegisteredExtensionPage;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Capell\Tests\Support\FilamentNotificationSnapshots;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Tables\Columns\Column;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Spatie\LaravelSettings\Settings;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class)->group('extension');

dataset('package list', ['cached' => [true], 'not cached' => [false]]);

afterEach(function (): void {
    $before = $this->packageListBefore ?? null;

    if ($before !== null) {
        $path = resolve(PackageCacheFreshness::class)->cachePath();
        is_string($before) ? File::put($path, $before) : File::delete($path);
    }
});

function grantExtensionsPageAccess(): void
{
    Permission::create(['name' => 'View:ExtensionsPage', 'guard_name' => 'web']);
    test()->actingAsAdmin();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage');
}

function grantExtensionsPageViewOnlyAccess(): void
{
    Permission::create(['name' => 'View:ExtensionsPage', 'guard_name' => 'web']);
    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage');
}

function grantExtensionsPageManagementAccess(): void
{
    grantExtensionsPageAccess();

    Permission::create(['name' => ExtensionsPage::MANAGE_PERMISSION, 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo(ExtensionsPage::MANAGE_PERMISSION);
}

/** @return array{available: bool, installed: bool, enabled: bool} */
function extensionLifecycleState(string $packageName): array
{
    return [
        'available' => CapellCore::hasPackage($packageName),
        'installed' => CapellCore::isPackageInstalled($packageName),
        'enabled' => CapellCore::isPackageEnabled($packageName),
    ];
}

function extensionPackagePath(): string
{
    return __DIR__;
}

/**
 * Pin the panel to its own in-request removal path.
 *
 * These tests describe what a Capell site with no Marketplace does. With the
 * Marketplace present the same click is handed to a worker instead — that
 * routing is covered by ExtensionRemovalRouterTest and the Marketplace
 * coordinator's own tests — and leaving it to whichever packages happen to be
 * registered would make these assertions depend on the test app's composition
 * rather than on the panel.
 */
function useInRequestExtensionRemoval(): void
{
    app()->bind(ExtensionRemovalCoordinator::class, InRequestExtensionRemovalCoordinator::class);
}

/**
 * Production has its list of packages cached, and so has this suite after `optimize`: a removal then builds the list again
 * in a process of its own. The file belongs to the whole test process, so afterEach puts back what was there.
 */
function cachePackageList(bool $isCached): void
{
    $path = resolve(PackageCacheFreshness::class)->cachePath();
    test()->packageListBefore = File::exists($path) ? File::get($path) : false;
    $isCached ? File::put($path, '<?php return [];') : File::delete($path);
}

function fakeExtensionsPageComposerAvailability(): void
{
    useInRequestExtensionRemoval();

    app()->instance(InstalledExtensionRepository::class, new class
    {
        public function isAvailable(string $composerName, ?string $path = null): bool
        {
            return true;
        }

        public function has(string $composerName): bool
        {
            return false;
        }
    });
}

it('uses extensions naming for the local extensions page', function (): void {
    expect(ExtensionsPage::getNavigationLabel())->toBe(__('capell-admin::navigation.extensions'))
        ->and(resolve(ExtensionsPage::class)->getTitle())->toBe(__('capell-admin::generic.extensions'))
        ->and(resolve(ExtensionsPage::class)->getSubheading())->toBe(__('capell-admin::generic.extensions_info'));
});

it('routes Extensions dashboard content actions and configured widgets through stable zones', function (): void {
    grantExtensionsPageAccess();

    /** @var array<string, AdminZoneContextData> $seenContexts */
    $seenContexts = [];
    $registry = resolve(AdminZoneRegistry::class);

    $registry->register(new AdminZoneContributionData(
        zone: AdminZone::ExtensionsDashboardContentBefore,
        key: 'tests.extensions.content-before',
        resolver: static function (AdminZoneContextData $context) use (&$seenContexts): array {
            $seenContexts['before'] = $context;

            return [Section::make('stable_extensions_before')];
        },
    ));
    $registry->register(new AdminZoneContributionData(
        zone: AdminZone::ExtensionsDashboardContentAfter,
        key: 'tests.extensions.content-after',
        resolver: static function (AdminZoneContextData $context) use (&$seenContexts): array {
            $seenContexts['after'] = $context;

            return [Section::make('stable_extensions_after')];
        },
    ));
    $registry->register(new AdminZoneContributionData(
        zone: AdminZone::ExtensionsDashboardHeaderActions,
        key: 'tests.extensions.header-action',
        resolver: static fn (): array => [Action::make('stableExtensionsHeaderAction')->label('Contributed header action')],
        position: ExtensionPosition::after('capell-admin.extensions.dashboard.header-actions'),
    ));
    $registry->register(new AdminZoneContributionData(
        zone: AdminZone::ExtensionsDashboardHeaderWidgets,
        key: 'tests.extensions.header-widget',
        resolver: static fn (): array => [TestDashboardFilamentWidgetForRegistrar::make()],
        position: ExtensionPosition::after('capell-admin.extensions.dashboard.header-widgets'),
    ));

    $editor = Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertSee('stable_extensions_before')
        ->assertSee('stable_extensions_after')
        ->assertActionExists('stableExtensionsHeaderAction')
        ->assertSee('Contributed header action')
        ->assertSeeLivewire(TestDashboardFilamentWidgetForRegistrar::class);
    $page = $editor->instance();

    expect($seenContexts['before']->user)->toBe(test()->authenticatedUser())
        ->and($seenContexts['before']->subject)->toBe($page)
        ->and($seenContexts['after']->user)->toBe(test()->authenticatedUser())
        ->and($seenContexts['after']->subject)->toBe($page);
});

it('keeps the Extensions sidebar item free of a count badge even when an extension needs attention', function (): void {
    grantExtensionsPageAccess();
    fakeExtensionsPageComposerAvailability();

    $healthyManifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/healthy-extension',
        overrides: [
            'displayName' => 'Healthy Extension',
            'version' => '1.0.0',
            'commercial' => [
                'proposedLicense' => 'paid',
            ],
        ],
    ));
    $unhealthyManifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/unhealthy-extension',
        overrides: [
            'displayName' => 'Unhealthy Extension',
            'version' => '1.0.0',
        ],
    ));

    resolve(CapellPackageRegistry::class)->fill([
        $healthyManifest->name => $healthyManifest,
        $unhealthyManifest->name => $unhealthyManifest,
    ]);

    CapellCore::registerManifestPackage($healthyManifest);
    CapellCore::registerManifestPackage($unhealthyManifest);

    CapellExtension::query()->create([
        'composer_name' => 'vendor/healthy-extension',
        'name' => 'Healthy Extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
        'metadata' => [
            'latest_version' => '1.2.0',
        ],
    ]);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/unhealthy-extension',
        'name' => 'Unhealthy Extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    ExtensionHealthAlert::query()->create([
        'alert_id' => 'unhealthy-extension-warning',
        'source' => 'marketplace',
        'composer_name' => 'vendor/unhealthy-extension',
        'severity' => ExtensionHealthAlertSeverity::Warning,
        'category' => ExtensionHealthAlertCategory::Security,
        'title' => 'Security warning',
        'message' => 'Review the unhealthy extension.',
        'required_action' => 'review',
        'runtime_disabled' => false,
        'protected_actions_blocked' => false,
        'issued_at' => now(),
        'signature' => 'test-signature',
    ]);

    expect(ExtensionsPage::getNavigationBadge())->toBeNull()
        ->and(ExtensionsPage::getNavigationBadgeColor())->toBeNull();

    // The page itself still flags the problem: Needs attention and Update available are the only counts.
    $stats = domXPath(Livewire::test(ExtensionStatsOverviewFilamentWidget::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::generic.extension_operations_tab_needs_attention'))
        ->html());

    expect($stats->query('//*[contains(concat(" ", normalize-space(@class), " "), " capell-extension-stat ")]'))->toHaveCount(2)
        ->and(trim(domElement($stats, '//*[@data-extension-tile="updates"]')->textContent))->toContain('1');

    // Two tiles a row on phones, side by side from medium screens.
    $grid = domElement($stats, '//*[contains(concat(" ", normalize-space(@class), " "), " fi-section-content " )]');
    preg_match_all('/(--cols-[a-z]+)\s*:\s*repeat\((\d+),\s*minmax\(0,\s*1fr\)\)/', domAttribute($grid, 'style'), $matches, PREG_SET_ORDER);

    expect(collect($matches)->mapWithKeys(fn (array $match): array => [$match[1] => (int) $match[2]])->all())
        ->toMatchArray(['--cols-default' => 2, '--cols-md' => 2]);
});

it('hides the extension health widget when there are no critical or warning alerts', function (): void {
    grantExtensionsPageAccess();
    fakeExtensionsPageComposerAvailability();

    expect(ExtensionHealthFilamentWidget::canView())->toBeFalse();
});

it('shows the extension health widget when critical or warning alerts exist', function (): void {
    grantExtensionsPageAccess();
    fakeExtensionsPageComposerAvailability();

    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/warning-extension',
        overrides: [
            'displayName' => 'Warning Extension',
            'version' => '1.0.0',
        ],
    ));

    resolve(CapellPackageRegistry::class)->fill([
        $manifest->name => $manifest,
    ]);

    CapellCore::registerManifestPackage($manifest);

    CapellExtension::query()->create([
        'composer_name' => 'vendor/warning-extension',
        'name' => 'Warning Extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    ExtensionHealthAlert::query()->create([
        'alert_id' => 'warning-extension-health',
        'source' => 'marketplace',
        'composer_name' => 'vendor/warning-extension',
        'severity' => ExtensionHealthAlertSeverity::Warning,
        'category' => ExtensionHealthAlertCategory::Security,
        'title' => 'Security warning',
        'message' => 'Review the warning extension.',
        'required_action' => 'review',
        'runtime_disabled' => false,
        'protected_actions_blocked' => false,
        'issued_at' => now(),
        'signature' => 'test-signature',
    ]);

    expect(ExtensionHealthFilamentWidget::canView())->toBeTrue();
});

it('renders package contributed content before the extensions table', function (): void {
    grantExtensionsPageAccess();

    app()->bind('tests.extensions-page-extender', fn (): ExtensionsPageExtender => new class implements ExtensionsPageExtender
    {
        /** @return array<int, HtmlString> */
        public function getBeforeTableContent(ExtensionsPage $page): array
        {
            return [new HtmlString('<section>Package contributed alert</section>')];
        }
    });
    app()->tag('tests.extensions-page-extender', ExtensionsPageExtender::TAG);

    Livewire::test(ExtensionActionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertSeeHtml('<section>Package contributed alert</section>');
});

it('does not render an empty extension actions widget shell', function (): void {
    grantExtensionsPageAccess();

    $containerReflection = new ReflectionClass(app());
    $tagsProperty = $containerReflection->getProperty('tags');
    $registeredTags = $tagsProperty->getValue(app());
    $registeredTags[ExtensionsPageExtender::TAG] = [];
    $tagsProperty->setValue(app(), $registeredTags);

    app()->bind('tests.empty-extensions-page-extender', fn (): ExtensionsPageExtender => new class implements ExtensionsPageExtender
    {
        public function getBeforeTableContent(ExtensionsPage $page): array
        {
            return [];
        }
    });
    app()->tag('tests.empty-extensions-page-extender', ExtensionsPageExtender::TAG);

    expect(ExtensionActionsFilamentWidget::canView())->toBeFalse();
});

it('renders extension dashboard Filament widgets as header widgets above the installed extensions table', function (): void {
    grantExtensionsPageAccess();

    $settings = AdminSettings::instance();
    $settings->enabled_widgets = [
        'extensions.stats' => true,
        'extensions.installed' => true,
    ];
    $settings->widget_order = [
        'extensions.installed' => 130,
    ];
    $settings->save();

    $editor = Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertSeeLivewire(ExtensionStatsOverviewFilamentWidget::class);
    $page = domXPath($editor->html());
    $widgets = domElement($page, '//*[@x-data[contains(., "headerWidgets")]]');
    $widgetNames = array_map(
        static fn (DOMElement $element): string => domAttribute($element, 'wire:name'),
        domElements($page, './/*[@*[name()="wire:name"]]', $widgets),
    );

    expect($widgetNames[0] ?? null)->toBe(Livewire::new(ExtensionStatsOverviewFilamentWidget::class)->getName())
        ->and($widgetNames)->not->toContain(Livewire::new(InstalledExtensionsFilamentWidget::class)->getName())
        ->and(AdminSettings::instance()->refresh()->enabled_widgets)
        ->toHaveKey('extensions.stats', true);
});

it('preserves a disabled extension statistics widget when rendering the dashboard', function (): void {
    grantExtensionsPageAccess();
    $settings = AdminSettings::instance();
    $settings->enabled_widgets = array_replace($settings->enabled_widgets, ['extensions.stats' => false]);
    $settings->save();

    $editor = Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::generic.extensions_tab_installed'))
        ->assertSee(__('capell-admin::generic.extensions_tab_uninstalled'));
    $widgetName = Livewire::new(ExtensionStatsOverviewFilamentWidget::class)->getName();

    expect(domElements(domXPath($editor->html()), '//*[@*[name()="wire:name"] = "' . $widgetName . '"]'))->toBe([])
        ->and(AdminSettings::instance()->refresh()->enabled_widgets)->toHaveKey('extensions.stats', false);
});

it('says everything is up to date when the Update available list is empty', function (): void {
    grantExtensionsPageAccess();
    bindFakeAction(ListExtensionManagementEntriesAction::class, []);

    $emptyHeading = fn (string $tab): string => trim(domElement(
        domXPath(Livewire::withQueryParams(['tab' => $tab])->test(ExtensionsPage::class)->assertSuccessful()->html()),
        '//*[contains(concat(" ", normalize-space(@class), " "), " fi-ta-empty-state-heading ")]',
    )->textContent);

    expect($emptyHeading('updates'))->toBe(__('capell-admin::generic.extensions_up_to_date_heading'))
        ->and($emptyHeading('uninstalled'))->toBe('Nothing else to add here')
        ->and($emptyHeading('installed'))->toBe(__('capell-admin::generic.no_extensions_available_heading'));
});

it('shows the update count the Extensions page passes in without listing the extensions again', function (): void {
    grantExtensionsPageAccess();
    $listing = bindFakeAction(ListExtensionManagementEntriesAction::class, []);

    $tiles = domXPath(Livewire::test(ExtensionStatsOverviewFilamentWidget::class, [
        'activeTab' => 'updates',
        'tileCounts' => ['installed' => 7, 'uninstalled' => 5, 'updates' => 3],
    ])->assertSuccessful()->html());

    expect(trim(domElement($tiles, '//*[@data-extension-tile="updates"]')->textContent))->toContain('3')
        ->and($tiles->query('//*[@data-extension-tile="installed"] | //*[@data-extension-tile="uninstalled"]'))->toHaveCount(0)
        ->and(domAttribute(domElement($tiles, '//*[@data-extension-tile="updates"]'), 'aria-current'))->toBe('true')
        ->and($listing->called)->toBeFalse();
});

it('shows no counts at all when nothing needs the owner to act', function (): void {
    grantExtensionsPageAccess();
    bindFakeAction(ListExtensionManagementEntriesAction::class, []);

    $page = domXPath(Livewire::test(ExtensionStatsOverviewFilamentWidget::class)
        ->assertSuccessful()
        ->assertDontSee(__('capell-admin::generic.extension_operations_tab_needs_attention'))
        ->html());

    expect($page->query('//*[contains(concat(" ", normalize-space(@class), " "), " capell-extension-stat ")]'))->toHaveCount(0);
});

it('lists the extensions plainly, opening on the ones you added', function (): void {
    grantExtensionsPageAccess();

    $page = Livewire::test(ExtensionsPage::class)->instance();
    $table = $page->getTable();

    expect($table->getContentGrid())->toBeNull()
        ->and($page->activeExtensionTab())->toBe('installed')
        ->and(array_keys($page->getTabs()))->not->toContain('all')
        ->and($table->getPaginationPageOptions())->toBe([24, 48, 96, 'all']);
});

it('does not poll extension stats while the extensions page is idle', function (): void {
    grantExtensionsPageAccess();
    $editor = Livewire::test(ExtensionStatsOverviewFilamentWidget::class)->assertSuccessful();
    $page = domXPath($editor->html());

    expect(domCount($page, '//@*[starts-with(name(), "wire:poll")]'))->toBe(0);
});

it('can not render extensions page without permission', function (): void {
    test()->actingAsUser();

    get(ExtensionsPage::getUrl())->assertForbidden();
});

it('lists editable extension management entries from registered pages', function (): void {
    grantExtensionsPageAccess();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
        description: 'Local extension description',
    );
    CapellCore::getPackage('vendor/local-extension')->url = 'https://author.example/extensions/local-extension';
    CapellCore::forcePackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertSeeHtml('capell-extension-row-record')
        ->assertSeeHtml('data-extension-row="vendor/local-extension"')
        ->assertSee('Local Extension')
        ->assertSee('Local extension description')
        ->assertSee('1.2.3')
        ->assertDontSee(__('capell-admin::button.download'))
        ->assertDontSee(__('capell-admin::button.remove_package'))
        ->assertTableActionExists('openExtension', fn (Action $action): bool => $action->getTooltip() === null)
        ->assertTableActionHasUrl('openExtension', UpgradePage::getUrl(), record: 'vendor/local-extension')
        ->assertTableActionDoesNotExist('openExtensionWebsite')
        ->assertTableActionExists('enableExtension')
        ->assertTableActionDoesNotExist('disableExtension')
        ->assertTableActionExists('uninstallExtension', fn (Action $action): bool => $action->getTooltip() === null, record: 'vendor/local-extension')
        ->assertTableActionVisible('uninstallExtension', record: 'vendor/local-extension')
        ->assertTableBulkActionDoesNotExist('uninstallExtensions');

    $extensionRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'vendor/local-extension');

    expect($extensionRecord['label'] ?? null)->toBe('Local Extension')
        ->and($extensionRecord['primaryUrl'] ?? null)->toBe(UpgradePage::getUrl())
        ->and($extensionRecord['externalUrl'] ?? null)->toBe(MarketplaceAssetUrl::webUrl() . '/extensions/local-extension');
});

it('renders catalogue release metadata on installed extension cards', function (): void {
    grantExtensionsPageAccess();

    CapellCore::registerPackage(
        name: 'capell-app/beta-suite',
        path: extensionPackagePath(),
        version: '1.2.3',
        description: 'Beta extension description',
    );
    CapellCore::forcePackageInstalled('capell-app/beta-suite');
    CapellAdmin::registerExtensionPage('capell-app/beta-suite', UpgradePage::class);

    $provider = new FakeExtensionCatalogueMetadataProvider([
        'capell-app/beta-suite' => new ExtensionCatalogueMetadataData(
            catalogueRole: 'extension',
            maturity: 'beta',
            maturityLabel: 'Beta',
        ),
    ]);
    app()->instance(FakeExtensionCatalogueMetadataProvider::class, $provider);
    app()->tag(FakeExtensionCatalogueMetadataProvider::class, ExtensionCatalogueMetadataProvider::TAG);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertSeeHtml('data-release-status="beta"')
        ->assertSee(__('capell-admin::marketplace.release_status.beta'));

    $extensionRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'capell-app/beta-suite');

    expect($extensionRecord)->toMatchArray([
        'catalogueRole' => 'extension',
        'maturity' => 'beta',
        'maturityLabel' => 'Beta',
    ]);
});

it('surfaces the package documentation url on extension management entries', function (): void {
    grantExtensionsPageAccess();

    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
        description: 'Local extension description',
    );
    CapellCore::getPackage('vendor/local-extension')->documentationUrl = 'https://docs.capell.app/packages/local-extension';
    CapellCore::forcePackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    $extensionRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'vendor/local-extension');

    expect($extensionRecord['documentationUrl'] ?? null)->toBe('https://docs.capell.app/packages/local-extension');
});

it('searches extension management entries by label and package name', function (): void {
    grantExtensionsPageAccess();

    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage', 'View:UpgradePage');

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
        description: 'Local extension description',
    );
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/local-extension',
        overrides: [
            'displayName' => 'Local Extension',
            'description' => 'Local extension description',
            'version' => '1.2.3',
        ],
    ));
    $peekManifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'pboivin/filament-peek',
        overrides: [
            'displayName' => 'Filament Peek',
            'description' => 'Preview pages from the admin panel.',
            'version' => '1.0.0',
            'visibility' => 'support',
            'product' => ['group' => 'Developer tools'],
        ],
    ));
    resolve(CapellPackageRegistry::class)->fill([
        $manifest->name => $manifest,
        $peekManifest->name => $peekManifest,
    ]);
    CapellCore::registerManifestPackage($manifest);
    CapellCore::registerManifestPackage($peekManifest);
    CapellCore::forcePackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    CapellCore::registerPackage(
        name: 'pboivin/filament-peek',
        path: extensionPackagePath(),
        version: '1.0.0',
        description: 'Preview pages from the admin panel.',
    );
    CapellCore::getPackage('pboivin/filament-peek')->visibility = 'support';
    CapellCore::forcePackageInstalled('pboivin/filament-peek');

    CapellCore::registerPackage(
        name: 'vendor/analytics-suite',
        path: extensionPackagePath(),
        version: '2.0.0',
        description: 'Insights dashboard tools',
    );
    CapellCore::forcePackageInstalled('vendor/analytics-suite');
    CapellAdmin::registerExtensionPage('vendor/analytics-suite', SettingsPage::class);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->searchTable('analytics')
        ->assertCanSeeTableRecords([
            'vendor/analytics-suite',
        ])
        ->assertCanNotSeeTableRecords([
            'vendor/local-extension',
        ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->searchTable('vendor/local-extension')
        ->assertCanSeeTableRecords([
            'vendor/local-extension',
        ])
        ->assertCanNotSeeTableRecords([
            'vendor/analytics-suite',
        ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->searchTable('peek')
        ->assertCanNotSeeTableRecords([
            'pboivin/filament-peek',
            'vendor/analytics-suite',
            'vendor/local-extension',
        ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertTableFilterExists('extension_filters')
        ->filterTable('extension_filters', ['tag' => 'Developer tools'])
        ->assertCanNotSeeTableRecords([
            'pboivin/filament-peek',
            'vendor/analytics-suite',
            'vendor/local-extension',
        ]);
});

it('hides the marketplace package from the local extensions list', function (): void {
    grantExtensionsPageAccess();

    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    foreach (['marketplace'] as $packageDirectory) {
        $manifest = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../../../' . $packageDirectory . '/capell.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        throw_unless(is_array($manifest), RuntimeException::class, 'Expected package manifest to decode.');

        CapellCore::registerManifestPackage(CapellManifestData::fromArray($manifest));
        CapellCore::forcePackageInstalled((string) $manifest['name']);
    }

    CapellAdmin::registerExtensionPage('capell-app/marketplace', UpgradePage::class);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertCanNotSeeTableRecords([
            'capell-app/marketplace',
        ]);
});

it('filters extensions from the Installed, Available and Update available tiles, whose counts match the list', function (): void {
    grantExtensionsPageAccess();

    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage', 'View:UpgradePage');

    CapellCore::registerPackage(
        name: 'vendor/enabled-extension',
        path: extensionPackagePath(),
        version: '1.0.0',
        description: 'Enabled extension description',
    );
    CapellCore::markPackageInstalled('vendor/enabled-extension');
    CapellAdmin::registerExtensionPage('vendor/enabled-extension', SettingsPage::class);

    CapellCore::registerPackage(
        name: 'vendor/disabled-extension',
        path: extensionPackagePath(),
        version: '1.0.0',
        description: 'Disabled extension description',
    );
    CapellCore::markPackageInstalled('vendor/disabled-extension');
    DisablePackageAction::run(CapellCore::getPackage('vendor/disabled-extension'));
    CapellAdmin::registerExtensionPage('vendor/disabled-extension', UpgradePage::class);

    CapellCore::registerPackage(
        name: 'vendor/uninstalled-extension',
        path: extensionPackagePath(),
        version: '1.0.0',
        description: 'Uninstalled extension description',
    );
    CapellAdmin::registerExtensionPage('vendor/uninstalled-extension', UpgradePage::class);

    $updateManifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/update-extension',
        surfaces: ['admin'],
        overrides: ['version' => '1.0.0'],
    ));
    $registry = resolve(CapellPackageRegistry::class);
    $registry->fill([...$registry->all(), $updateManifest->name => $updateManifest]);
    CapellCore::registerManifestPackage($updateManifest);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/update-extension',
        'name' => 'Update Extension',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
        'metadata' => ['latest_version' => '1.1.0'],
    ]);
    CapellAdmin::registerExtensionPage('vendor/update-extension', SettingsPage::class);

    $page = resolve(ExtensionsPage::class);
    $listed = fn (string $status): array => collect($page->getExtensionsData(filters: ['installedStatus' => $status]))->pluck('packageName')->all();

    expect($listed('all'))
        ->toContain('vendor/enabled-extension', 'vendor/disabled-extension', 'vendor/uninstalled-extension', 'vendor/update-extension')
        ->and($listed('installed'))->toContain('vendor/enabled-extension', 'vendor/disabled-extension', 'vendor/update-extension')->not->toContain('vendor/uninstalled-extension')
        ->and($listed('uninstalled'))->toContain('vendor/uninstalled-extension')->not->toContain('vendor/enabled-extension')->not->toContain('vendor/disabled-extension')
        ->and($listed('updates'))->toBe(['vendor/update-extension']);

    $page->extensionTablePinnedPackageName = 'vendor/uninstalled-extension';
    $page->extensionTablePinnedIndex = 0;

    expect(collect($page->getExtensionsData())->pluck('packageName')->first())
        ->toBe('vendor/uninstalled-extension');

    $tiles = domXPath(Livewire::withQueryParams(['tab' => 'updates'])->test(ExtensionStatsOverviewFilamentWidget::class)->assertSuccessful()->html());
    $tile = fn (string $tab): DOMElement => domElement($tiles, '//*[@data-extension-tile="' . $tab . '"]');

    expect(trim($tile('updates')->textContent))->toContain((string) count($listed('updates')))
        ->and($tiles->query('//*[@data-extension-tile="installed"] | //*[@data-extension-tile="uninstalled"]'))->toHaveCount(0)
        ->and(domAttribute($tile('updates'), 'aria-current'))->toBe('true')
        ->and(trim($tile('updates')->textContent))->toContain(__('capell-admin::generic.extension_tiles.selected'))
        ->and(domAttribute($tile('updates'), 'href'))->toBe(ExtensionsPage::getUrl());

    Livewire::withQueryParams(['tab' => 'updates'])
        ->test(ExtensionsPage::class)
        ->assertCanSeeTableRecords(['vendor/update-extension'])
        ->assertCanNotSeeTableRecords(['vendor/enabled-extension', 'vendor/disabled-extension', 'vendor/uninstalled-extension'])
        ->set('activeTab', 'installed')
        ->assertCanSeeTableRecords(['vendor/enabled-extension', 'vendor/disabled-extension', 'vendor/update-extension'])
        ->assertCanNotSeeTableRecords(['vendor/uninstalled-extension'])
        ->set('activeTab', 'uninstalled')
        ->assertCanSeeTableRecords(['vendor/uninstalled-extension'])
        ->assertCanNotSeeTableRecords(['vendor/enabled-extension', 'vendor/disabled-extension']);
});

it('sorts extension management entries by the latest install or update time by default', function (): void {
    grantExtensionsPageAccess();

    foreach ([
        'vendor/older-extension' => ['Older Extension', now()->subDays(10), now()->subDays(2)],
        'vendor/newly-installed-extension' => ['Newly Installed Extension', now()->subHour(), now()->subHour()],
        'vendor/recently-updated-extension' => ['Recently Updated Extension', now()->subDays(7), now()],
    ] as $packageName => [$label, $installedAt, $updatedAt]) {
        CapellCore::registerPackage(
            name: $packageName,
            path: extensionPackagePath(),
            version: '1.0.0',
            description: $label . ' description',
        );
        CapellCore::forcePackageInstalled($packageName);
        CapellAdmin::registerExtensionPage($packageName, PlainRegisteredExtensionPage::class);

        $extension = CapellExtension::query()->create([
            'composer_name' => $packageName,
            'name' => $label,
            'version' => '1.0.0',
            'status' => ExtensionStatusEnum::Enabled,
            'installed_at' => $installedAt,
        ]);
        $extension->forceFill(['updated_at' => $updatedAt])->saveQuietly();
    }

    expect(collect(resolve(ExtensionsPage::class)->getExtensionsData())->pluck('packageName')->take(3)->all())->toBe([
        'vendor/recently-updated-extension',
        'vendor/newly-installed-extension',
        'vendor/older-extension',
    ]);

    expect(collect(resolve(ExtensionsPage::class)->getExtensionsData(search: 'extension', filters: ['sort' => 'name']))->pluck('packageName')->take(3)->all())->toBe([
        'vendor/newly-installed-extension',
        'vendor/older-extension',
        'vendor/recently-updated-extension',
    ]);

    expect(collect(resolve(ExtensionsPage::class)->getExtensionsData(search: 'extension', filters: ['sort' => 'name_desc']))->pluck('packageName')->take(3)->all())->toBe([
        'vendor/recently-updated-extension',
        'vendor/older-extension',
        'vendor/newly-installed-extension',
    ]);

    Livewire::test(ExtensionsPage::class)
        ->assertTableColumnExists('name', fn (Column $column): bool => $column->isSortable())
        ->set('tableSort', 'name:asc')
        ->assertCanSeeTableRecords([
            'vendor/newly-installed-extension',
            'vendor/older-extension',
            'vendor/recently-updated-extension',
        ], inOrder: true)
        ->set('tableSort', 'name:desc')
        ->assertCanSeeTableRecords([
            'vendor/recently-updated-extension',
            'vendor/older-extension',
            'vendor/newly-installed-extension',
        ], inOrder: true);
});

it('renders manifest metadata for installed extension packages', function (): void {
    grantExtensionsPageAccess();
    fakeExtensionsPageComposerAvailability();

    Permission::create(['name' => 'View:EditorialTools', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:EditorialTools');

    Route::get('/admin/editorial-tools', fn (): string => 'editorial')->name('capell.admin.editorial-tools');

    $packagePath = sys_get_temp_dir() . '/capell-editorial-tools-' . bin2hex(random_bytes(4));
    mkdir($packagePath . '/docs/assets/marketplace', recursive: true);
    file_put_contents(
        $packagePath . '/docs/assets/marketplace/extension-card.png',
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', strict: true),
    );

    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/editorial-tools',
        surfaces: ['admin'],
        overrides: [
            'displayName' => 'Editorial Tools',
            'version' => '1.0.0',
            'product' => ['group' => 'Publishing', 'tier' => 'premium', 'bundle' => 'publishing'],
            'commercial' => [
                'proposedLicense' => 'paid',
                'requestedCertification' => 'first-party',
                'supportPolicy' => 'priority',
                'privateDocsRequested' => true,
            ],
            'contributes' => [
                [
                    'type' => 'admin-page',
                    'class' => 'Vendor\\EditorialTools\\Pages\\EditorialToolsPage',
                    'label' => 'Editorial tools',
                    'permission' => 'View:EditorialTools',
                    'managementRoute' => 'capell.admin.editorial-tools',
                ],
                [
                    'type' => 'dashboard-widget',
                    'class' => 'Vendor\\EditorialTools\\Widgets\\EditorialQueueWidget',
                    'surface' => 'admin',
                ],
            ],
            'marketplace' => [
                'screenshots' => [
                    [
                        'path' => 'docs/assets/marketplace/extension-card.png',
                        'alt' => 'Editorial tools extension preview image',
                        'caption' => 'Editorial tools extension preview',
                    ],
                ],
            ],
        ],
    ), $packagePath);

    resolve(CapellPackageRegistry::class)->fill([
        $manifest->name => $manifest,
    ]);

    CapellCore::registerManifestPackage($manifest);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/editorial-tools',
        'name' => 'Editorial Tools',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
        'metadata' => [
            'latest_version' => '1.2.0',
            'certification_status' => 'first-party',
        ],
    ]);

    $blockedManifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/blocked-commerce',
        surfaces: ['admin'],
        overrides: [
            'displayName' => 'Blocked Commerce',
            'version' => '1.0.0',
            'product' => ['group' => 'Commerce', 'tier' => 'premium', 'bundle' => 'commerce'],
            'commercial' => [
                'proposedLicense' => 'paid',
                'requestedCertification' => 'community',
                'supportPolicy' => 'standard',
                'privateDocsRequested' => false,
            ],
        ],
    ));
    $freeManifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/free-tools',
        surfaces: ['admin'],
        overrides: [
            'displayName' => 'Free Tools',
            'version' => '1.0.0',
            'product' => ['group' => 'Publishing', 'tier' => 'free', 'bundle' => 'starter'],
            'commercial' => [
                'proposedLicense' => 'free',
                'requestedCertification' => 'community',
            ],
        ],
    ));

    resolve(CapellPackageRegistry::class)->fill([
        $manifest->name => $manifest,
        $blockedManifest->name => $blockedManifest,
    ]);

    CapellCore::registerManifestPackage($blockedManifest);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/blocked-commerce',
        'name' => 'Blocked Commerce',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
        'is_paid_marketplace_extension' => true,
        'marketplace_runtime_status' => 'revoked',
        'marketplace_runtime_allowed' => false,
    ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableFilterExists('extension_filters')
        ->assertSee('Editorial Tools')
        ->assertSee('Blocked Commerce')
        ->assertTableActionExists('viewExtensionDetails')
        ->mountTableAction('viewExtensionDetails', 'vendor/editorial-tools')
        ->assertMountedActionModalSee(__('capell-admin::generic.extension_details_paid'))
        ->assertMountedActionModalSee(__('capell-admin::generic.extension_details_latest'))
        ->assertMountedActionModalSee('1.2.0')
        ->assertMountedActionModalSee('/admin/editorial-tools')
        ->unmountTableAction()
        ->assertTableActionHasUrl('openExtension', url('/admin/editorial-tools'), record: 'vendor/editorial-tools');

    $extensionRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'vendor/editorial-tools');
    $blockedRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'vendor/blocked-commerce');
    $extensionRecord = expectPresent($extensionRecord);
    $blockedRecord = expectPresent($blockedRecord);

    expect($extensionRecord['tier'] ?? null)->toBe('premium')
        ->and($extensionRecord['certification'] ?? null)->toBe('first-party')
        ->and($extensionRecord['contributionCount'] ?? null)->toBe(2)
        ->and($extensionRecord['latestVersion'] ?? null)->toBe('1.2.0')
        ->and($extensionRecord['imageUrl'] ?? null)->toContain('/admin/extension-asset')
        ->and($extensionRecord['imageUrls'][0] ?? null)->toContain('/admin/extension-asset')
        ->and($extensionRecord['primaryUrl'] ?? null)->toContain('/admin/editorial-tools')
        ->and($blockedRecord['blocked'] ?? null)->toBeTrue()
        ->and($blockedRecord['contributionCount'] ?? null)->toBe(0);

    $imageUrl = $extensionRecord['imageUrl'] ?? null;

    assert(is_string($imageUrl));

    get($imageUrl)
        ->assertOk();

    resolve(CapellPackageRegistry::class)->fill([
        $manifest->name => $manifest,
        $blockedManifest->name => $blockedManifest,
        $freeManifest->name => $freeManifest,
    ]);
    CapellCore::registerManifestPackage($freeManifest);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/free-tools',
        'name' => 'Free Tools',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSee('Blocked Commerce')
        ->assertSee('Editorial Tools')
        ->assertSee('Free Tools');

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->filterTable('extension_filters', ['price' => 'paid'])
        ->assertCanSeeTableRecords([
            'vendor/blocked-commerce',
            'vendor/editorial-tools',
        ])
        ->assertCanNotSeeTableRecords([
            'vendor/free-tools',
        ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->filterTable('extension_filters', ['health' => 'critical'])
        ->assertCanSeeTableRecords([
            'vendor/blocked-commerce',
        ])
        ->assertCanNotSeeTableRecords([
            'vendor/editorial-tools',
            'vendor/free-tools',
        ]);
});

it('hides extension lifecycle actions from users without management permission', function (): void {
    Permission::create(['name' => 'View:ExtensionsPage', 'guard_name' => 'web']);
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage');
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionHidden('enableExtension', record: 'vendor/local-extension')
        ->assertTableActionDoesNotExist('disableExtension')
        ->assertTableActionHidden('uninstallExtension', record: 'vendor/local-extension')
        ->assertTableActionHidden('deleteExtension', record: 'vendor/local-extension')
        ->assertTableBulkActionDoesNotExist('uninstallExtensions');
});

it('does not enable bulk selection on the extensions table', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    CapellCore::registerPackage(
        name: 'vendor/available-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/available-extension');
    CapellCore::registerPackage(
        name: 'vendor/dependent-extension',
        path: extensionPackagePath(),
        version: '1.0.0',
    );
    CapellCore::getPackage('vendor/dependent-extension')->requirements = ['vendor/available-extension'];
    CapellCore::markPackageInstalled('vendor/dependent-extension');
    CapellAdmin::registerExtensionPage('vendor/available-extension', UpgradePage::class);

    $component = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertSee('Available Extension')
        ->assertTableActionVisible('uninstallExtension', record: 'vendor/available-extension')
        ->assertTableActionEnabled('uninstallExtension', record: 'vendor/available-extension')
        ->assertTableBulkActionDoesNotExist('uninstallExtensions');

    expect($component->instance()->getTable()->isSelectionEnabled())->toBeFalse();
});

it('can re-enable a disabled extension from the extensions page', function (): void {
    grantExtensionsPageManagementAccess();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    DisablePackageAction::run(CapellCore::getPackage('vendor/local-extension'));
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    // Bug caught: turning an extension on left the scripts and styles of its pages answering 404.
    PutExtensionFilesInPlaceAction::shouldRun()->once()->andReturn(false);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionVisible('enableExtension', record: 'vendor/local-extension')
        ->callTableAction('enableExtension', record: 'vendor/local-extension')
        ->assertNotified(__('capell-admin::message.extension_files_failed'))
        ->assertDispatched('refresh-sidebar')
        ->assertTableActionHidden('enableExtension', record: 'vendor/local-extension')
        ->assertTableActionDoesNotExist('disableExtension');

    $enabledExtension = CapellExtension::query()
        ->where('composer_name', 'vendor/local-extension')
        ->first();

    expect($enabledExtension?->status)->toBe(ExtensionStatusEnum::Enabled)
        ->and(CapellCore::isPackageEnabled('vendor/local-extension'))->toBeTrue();
});

it('can re-enable a quarantined extension from the extensions page', function (): void {
    grantExtensionsPageManagementAccess();
    $packageName = 'vendor/quarantined-local-extension';

    CapellCore::registerPackage(
        name: $packageName,
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled($packageName);
    CapellCore::markPackageProviderQuarantined(
        name: $packageName,
        provider: 'Vendor\\Local\\ServiceProvider',
        reason: 'Provider registration failed.',
    );
    CapellAdmin::registerExtensionPage($packageName, UpgradePage::class);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionVisible('enableExtension', record: $packageName)
        ->callTableAction('enableExtension', record: $packageName)
        ->assertDispatched('refresh-sidebar');

    $extension = CapellExtension::query()->where('composer_name', $packageName)->firstOrFail();
    $events = $extension->provider_recovery_events ?? [];

    expect($extension->provider_recovery_state)->toBe(ExtensionProviderRecoveryStateEnum::Healthy)
        ->and($events[1]['event'])->toBe('reenabled');
});

it('does not expose quarantined extension recovery to users without management permission', function (): void {
    Permission::create(['name' => 'View:ExtensionsPage', 'guard_name' => 'web']);
    test()->actingAsUser();
    test()->authenticatedUser()->givePermissionTo('View:ExtensionsPage');
    $packageName = 'vendor/quarantined-viewer-extension';

    CapellCore::registerPackage(
        name: $packageName,
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled($packageName);
    CapellCore::markPackageProviderQuarantined(
        name: $packageName,
        provider: 'Vendor\\Local\\ServiceProvider',
        reason: 'Provider registration failed.',
    );
    CapellAdmin::registerExtensionPage($packageName, UpgradePage::class);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionHidden('enableExtension', record: $packageName);
});

it('can install an uninstalled local extension from the extensions page', function (): void {
    grantExtensionsPageManagementAccess();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    PutExtensionFilesInPlaceAction::shouldRun()->once()->andReturn(true);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionVisible('installExtension', record: 'vendor/local-extension')
        ->callTableAction('installExtension', record: 'vendor/local-extension')
        ->assertRedirect(ExtensionsPage::getUrl())
        ->assertNotDispatched('refresh-sidebar')
        ->assertNotified(__('capell-admin::message.extension_installed', [
            'extension' => 'Local Extension',
        ]));

    expect(CapellCore::isPackageInstalled('vendor/local-extension'))->toBeTrue();
});

it('reconciles persisted route caches before redirecting an installed extension', function (bool $writable): void {
    grantExtensionsPageManagementAccess();
    CapellCore::registerPackage(name: 'vendor/local-extension', path: extensionPackagePath(), version: '1.2.3');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);
    $cacheState = new class
    {
        public bool $exists = true;
    };
    $path = app()->getCachedRoutesPath();
    $files = Mockery::mock(Filesystem::class);
    $files->shouldReceive('exists')->andReturnUsing(static fn (string $candidate): bool => $candidate === $path && $cacheState->exists);
    $files->shouldReceive('delete')->once()->with($path)->andReturnUsing(static function () use ($writable, $cacheState): bool {
        $cacheState->exists = ! $writable;

        return $writable;
    });
    app()->instance(PrepareInstalledExtensionReloadAction::class, new PrepareInstalledExtensionReloadAction(app(), $files));
    $component = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->callTableAction('installExtension', record: 'vendor/local-extension');
    if ($writable) {
        $component->assertRedirect(ExtensionsPage::getUrl());
        expect($component->effects)->not->toHaveKey('redirectUsingNavigate');
        expect($cacheState->exists)->toBeFalse();
    } else {
        $component->assertNoRedirect()
            ->assertNotified(__('capell-admin::message.extension_install_failed', ['extension' => 'Local Extension']));
        expect(resolve(InstalledRuntimeLifecycle::class)->isUnavailable())->toBeTrue();
        $this->get('/admin')->assertStatus(503);
    }
})->with([true, false]);

it('shows uninstall actions for trusted package entries', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    CapellCore::registerPackage(
        name: 'capell-app/frontend',
        version: '1.2.3',
    );
    CapellAdmin::registerExtensionPage('capell-app/frontend', UpgradePage::class);

    $component = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionHidden('enableExtension', record: 'capell-app/frontend')
        ->assertTableActionVisible('uninstallExtension', record: 'capell-app/frontend')
        ->assertTableActionEnabled('uninstallExtension', record: 'capell-app/frontend')
        ->assertTableActionHidden('deleteExtension', record: 'capell-app/frontend')
        ->assertTableActionDoesNotExist('disableExtension')
        ->mountTableAction('uninstallExtension', 'capell-app/frontend')
        ->assertMountedActionModalSee(__('capell-admin::generic.uninstall_extension_description'))
        ->assertMountedActionModalDontSee(__('capell-admin::generic.extension_removal_mode_uninstall_only'))
        ->assertMountedActionModalDontSee(__('capell-admin::generic.extension_removal_mode_delete_package'))
        ->unmountTableAction();

    $extensionRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'capell-app/frontend');

    expect($extensionRecord['core'] ?? null)->toBeTrue()
        ->and($extensionRecord['installed'] ?? null)->toBeTrue()
        ->and($extensionRecord['enabled'] ?? null)->toBeTrue()
        ->and(CapellCore::getDependentInstalledPackages('capell-app/frontend')->pluck('name')->all())->toBe([]);

    $component
        ->callTableAction('uninstallExtension', record: 'capell-app/frontend')
        ->assertDispatched('refresh-sidebar')
        ->assertNotified(__('capell-admin::message.extension_uninstalled', [
            'extension' => 'Capell Frontend',
        ]));

    expect(CapellCore::isPackageInstalled('capell-app/frontend'))->toBeFalse();

    expect($component->instance()->getTable()->isSelectionEnabled())->toBeFalse();
});

it('can uninstall one extension from the extensions page', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionVisible('uninstallExtension', record: 'vendor/local-extension')
        ->assertTableActionHidden('deleteExtension', record: 'vendor/local-extension')
        ->mountTableAction('uninstallExtension', 'vendor/local-extension')
        ->assertMountedActionModalSee(__('capell-admin::generic.uninstall_extension_description'))
        ->assertMountedActionModalSee(__('capell-admin::generic.delete_extension_package'))
        ->assertMountedActionModalSee(__('capell-admin::generic.delete_extension_data'))
        ->assertMountedActionModalDontSee(__('capell-admin::generic.extension_removal_mode_uninstall_only'))
        ->assertMountedActionModalDontSee(__('capell-admin::generic.extension_removal_mode_delete_package'))
        ->unmountTableAction()
        ->assertTableBulkActionDoesNotExist('uninstallExtensions')
        ->callTableAction('uninstallExtension', record: 'vendor/local-extension')
        ->assertDispatched('refresh-sidebar')
        ->assertNotified(__('capell-admin::message.extension_uninstalled', [
            'extension' => 'Local Extension',
        ]));

    expect(CapellExtension::query()->where('composer_name', 'vendor/local-extension')->exists())->toBeFalse()
        ->and(CapellCore::isPackageInstalled('vendor/local-extension'))->toBeFalse();
});

it('can uninstall one extension from its card while keeping package files locally', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    $component = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionVisible('uninstallExtension', record: 'vendor/local-extension')
        ->assertTableActionHidden('deleteExtension', record: 'vendor/local-extension')
        ->callTableAction('uninstallExtension', record: 'vendor/local-extension')
        ->assertDispatched('refresh-sidebar')
        ->assertNotified(__('capell-admin::message.extension_uninstalled', [
            'extension' => 'Local Extension',
        ]));

    $component
        ->assertCanSeeTableRecords(['vendor/local-extension'])
        ->assertTableActionVisible('deleteExtension', record: 'vendor/local-extension');

    expect(CapellExtension::query()->where('composer_name', 'vendor/local-extension')->exists())->toBeFalse()
        ->and(CapellCore::isPackageInstalled('vendor/local-extension'))->toBeFalse()
        ->and(CapellCore::isPackageAvailable('vendor/local-extension'))->toBeTrue();
});

it('requires explicit confirmation before uninstalling an extension with dependents', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(
        name: 'vendor/base-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/base-extension');
    CapellCore::registerPackage(
        name: 'vendor/middle-extension',
        path: extensionPackagePath(),
        version: '1.0.0',
    );
    CapellCore::getPackage('vendor/middle-extension')->requirements = ['vendor/base-extension'];
    CapellCore::markPackageInstalled('vendor/middle-extension');
    CapellCore::registerPackage(
        name: 'vendor/top-extension',
        path: extensionPackagePath(),
        version: '1.0.0',
    );
    CapellCore::getPackage('vendor/top-extension')->requirements = ['vendor/middle-extension'];
    CapellCore::markPackageInstalled('vendor/top-extension');
    CapellAdmin::registerExtensionPage('vendor/base-extension', UpgradePage::class);

    $component = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionVisible('uninstallExtension', record: 'vendor/base-extension')
        ->assertTableActionEnabled('uninstallExtension', record: 'vendor/base-extension')
        ->mountTableAction('uninstallExtension', 'vendor/base-extension')
        ->assertMountedActionModalSee(trans_choice('capell-admin::generic.extension_uninstall_blocked_modal_dependents', 2, [
            'extensions' => 'Top Extension (vendor/top-extension), Middle Extension (vendor/middle-extension)',
        ]))
        ->assertMountedActionModalSee(__('capell-admin::generic.extension_uninstall_confirm_packages_label'))
        ->assertMountedActionModalSee('Top Extension (vendor/top-extension)')
        ->assertMountedActionModalSee('Middle Extension (vendor/middle-extension)')
        ->assertMountedActionModalSee('Base Extension (vendor/base-extension)')
        ->assertMountedActionModalDontSee(__('capell-admin::generic.extension_removal_mode_uninstall_only'))
        ->setTableActionData([
            'confirmed_package_names' => ['vendor/base-extension', 'vendor/middle-extension'],
        ])
        ->callMountedTableAction()
        ->assertNotified(__('capell-admin::message.extension_uninstall_confirmation_required'))
        ->assertNotNotified(__('capell-admin::message.extension_uninstalled', [
            'extension' => 'Base Extension',
        ]))
        ->callTableAction('uninstallExtension', record: 'vendor/base-extension', data: [
            'confirmed_package_names' => [
                'vendor/top-extension',
                'vendor/middle-extension',
                'vendor/base-extension',
            ],
        ])
        ->assertNotified(__('capell-admin::message.extensions_uninstalled', [
            'extensions' => 'Top Extension, Middle Extension, Base Extension',
        ]));

    $extensionRecord = collect($component->instance()->getExtensionsData(filters: ['installedStatus' => 'all']))
        ->firstWhere('id', 'vendor/base-extension');

    expect($extensionRecord)->toBeArray()
        ->and($extensionRecord['installed'] ?? null)->toBeFalse()
        ->and(CapellCore::isPackageInstalled('vendor/base-extension'))->toBeFalse()
        ->and(CapellCore::isPackageInstalled('vendor/middle-extension'))->toBeFalse()
        ->and(CapellCore::isPackageInstalled('vendor/top-extension'))->toBeFalse()
        ->and($component->instance()->getTable()->isSelectionEnabled())->toBeFalse();
});

it('shows an unavailable package modal for registry-missing installed records', function (): void {
    grantExtensionsPageManagementAccess();

    CapellExtension::query()->create([
        'composer_name' => 'vendor/missing-extension',
        'name' => 'Missing Extension',
        'description' => 'Local package is no longer registered.',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertSee('Missing Extension')
        ->assertTableActionVisible('uninstallExtension', record: 'vendor/missing-extension')
        ->assertTableActionEnabled('uninstallExtension', record: 'vendor/missing-extension')
        ->assertTableActionHidden('deleteExtension', record: 'vendor/missing-extension')
        ->assertTableActionExists('uninstallExtension', fn (Action $action): bool => ! $action->getModalSubmitAction() instanceof Action
            && $action->getModalCancelActionLabel() === __('capell-admin::button.close')
            && $action->getTooltip() === __('capell-admin::generic.extension_uninstall_blocked_package_unavailable'), record: 'vendor/missing-extension')
        ->mountTableAction('uninstallExtension', 'vendor/missing-extension')
        ->assertMountedActionModalSee(__('capell-admin::generic.extension_uninstall_blocked_package_unavailable'))
        ->assertMountedActionModalDontSee(__('capell-admin::generic.extension_removal_mode_uninstall_only'))
        ->unmountTableAction()
        ->callTableAction('uninstallExtension', record: 'vendor/missing-extension')
        ->assertNotNotified(__('capell-admin::message.extension_uninstalled', [
            'extension' => 'Missing Extension',
        ]));

    expect(CapellExtension::query()->where('composer_name', 'vendor/missing-extension')->exists())->toBeTrue();
});

it('can uninstall one extension and remove its Composer package files when requested', function (bool $isPackageListCached): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);
    cachePackageList($isPackageListCached);
    bindSuccessfulExtensionsPageComposerRemoveProcess('vendor/local-extension');

    // Ticking "delete the package files" turns this uninstall into a
    // web-triggered Composer write, so the host has to have opted into
    // server-side tooling exactly as the delete action already required.
    config()->set('capell.release_root_mode', 'mutable');
    config()->set('capell.server_side_tooling', true);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->mountTableAction('uninstallExtension', 'vendor/local-extension')
        ->assertMountedActionModalSee(__('capell-admin::generic.delete_extension_package'))
        ->setTableActionData([
            'delete_extension_package' => true,
        ])
        ->callMountedTableAction()
        ->assertNotified(__('capell-admin::message.extension_deleted', [
            'extension' => 'Local Extension',
        ]));

    expect(CapellExtension::query()->where('composer_name', 'vendor/local-extension')->exists())->toBeFalse()
        ->and(CapellCore::isPackageInstalled('vendor/local-extension'))->toBeFalse();
})->with('package list');

it('refuses a web triggered uninstall that deletes the package when server side tooling is disabled', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    config()->set('capell.release_root_mode', 'mutable');
    config()->set('capell.server_side_tooling', false);

    $factory = Mockery::mock(ProcessFactoryInterface::class);
    $factory->shouldNotReceive('make');

    app()->instance(ProcessFactoryInterface::class, $factory);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->mountTableAction('uninstallExtension', 'vendor/local-extension')
        ->setTableActionData([
            'delete_extension_package' => true,
        ])
        ->callMountedTableAction()
        ->assertNotified(__('capell-admin::message.extension_uninstall_failed', [
            'extension' => 'Local Extension',
        ]));
});

it('shows a focused failure notification when Composer package deletion fails', function (bool $isPackageListCached): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);
    cachePackageList($isPackageListCached);
    bindFailingExtensionsPageComposerRemoveProcess('vendor/local-extension');

    // The admin panel's deletion is a web-triggered Composer write, so the host
    // has to have opted into server-side tooling before Composer runs at all.
    // This test is about what happens when Composer itself fails.
    config()->set('capell.release_root_mode', 'mutable');
    config()->set('capell.server_side_tooling', true);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->callTableAction('uninstallExtension', record: 'vendor/local-extension')
        ->assertTableActionVisible('deleteExtension', record: 'vendor/local-extension')
        ->callTableAction('deleteExtension', record: 'vendor/local-extension')
        ->assertNotified(__('capell-admin::message.extension_uninstall_failed', [
            'extension' => 'Local Extension',
        ]));

    expect(CapellExtension::query()->where('composer_name', 'vendor/local-extension')->exists())->toBeFalse()
        ->and(CapellCore::isPackageInstalled('vendor/local-extension'))->toBeFalse();
})->with('package list');

it('says on Delete what became of the data, and deletes it only once', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();
    UninstallPackageActionDataDeleter::$deletedPackages = [];
    CapellExtension::query()->updateOrCreate(['composer_name' => 'capell-app/core'], ['status' => ExtensionStatusEnum::Enabled]);
    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        serviceProviderClass: UninstallPackageActionDataDeleter::class,
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);
    RemovePackageAction::mock()->shouldReceive('handle')->twice()->andThrow(new RuntimeException('The disk is full.'));

    $component = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->callTableAction('uninstallExtension', record: 'vendor/local-extension');

    // Uninstalled, and nobody asked for the data to go.
    expect(UninstallPackageActionDataDeleter::$deletedPackages)->toBe([]);

    // The first try deletes the data and cannot remove the files. The second must not delete again, and says the same.
    for ($try = 1; $try <= 2; $try++) {
        FilamentNotificationSnapshots::pull();
        $component->callTableAction('deleteExtension', record: 'vendor/local-extension');
        $body = (string) expectPresent(FilamentNotificationSnapshots::pull()->first(fn (Notification $notification): bool => $notification->getId() === 'extension-uninstall-failed'))->getBody();

        expect($body)->toContain(__('capell-admin::message.extension_data_deleted', ['extensions' => 'vendor/local-extension']))
            ->and($body)->not->toContain('The disk is full.')
            ->and(UninstallPackageActionDataDeleter::$deletedPackages)->toBe(['vendor/local-extension']);
    }
});

it('says on Uninstall what became of the data somebody wanted deleted', function (?string $provider, string $told): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();
    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        serviceProviderClass: $provider,
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->callTableAction('uninstallExtension', record: 'vendor/local-extension', data: ['delete_extension_data' => true]);

    $notice = expectPresent(FilamentNotificationSnapshots::pull()->first(fn (Notification $notification): bool => $notification->getId() === 'extension-uninstalled'));

    expect((string) $notice->getBody())->toContain($told);
})->with([
    'the extension deletes it' => [UninstallPackageActionDataDeleter::class, 'has been deleted'],
    'the extension has no step for it' => [null, 'was not deleted'],
]);

it('refuses a web triggered package deletion when server side tooling is disabled', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    config()->set('capell.release_root_mode', 'mutable');
    config()->set('capell.server_side_tooling', false);

    // Deleting the package from the admin panel is an unattended Composer write
    // driven by an HTTP request, which is exactly what CAPELL_SERVER_SIDE_TOOLING
    // gates on the install side. Composer must not run at all.
    $refusingFactory = Mockery::mock(ProcessFactoryInterface::class);
    $refusingFactory->shouldNotReceive('make');

    app()->instance(ProcessFactoryInterface::class, $refusingFactory);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->callTableAction('uninstallExtension', record: 'vendor/local-extension')
        ->assertTableActionVisible('deleteExtension', record: 'vendor/local-extension')
        ->callTableAction('deleteExtension', record: 'vendor/local-extension')
        ->assertNotified(__('capell-admin::message.extension_uninstall_failed', [
            'extension' => 'Local Extension',
        ]))
        ->assertNotNotified(__('capell-admin::message.extension_deleted', [
            'extension' => 'Local Extension',
        ]));
});

it('lists installed packages without a registered extension page in the installed widget', function (): void {
    grantExtensionsPageAccess();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
        description: 'Local extension description',
    );
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/local-extension',
        overrides: [
            'displayName' => 'Local Extension',
            'description' => 'Local extension description',
            'version' => '1.2.3',
        ],
    ));
    resolve(CapellPackageRegistry::class)->fill([
        $manifest->name => $manifest,
    ]);
    CapellCore::registerManifestPackage($manifest);
    CapellCore::forcePackageInstalled('vendor/local-extension');
    CapellExtension::query()->create([
        'composer_name' => 'vendor/local-extension',
        'name' => 'Local Extension',
        'description' => 'Local extension description',
        'version' => '1.2.3',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertSee('Local Extension')
        ->assertSee('Local extension description');

    $extensionRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'vendor/local-extension');

    expect($extensionRecord)->not->toBeNull()
        ->and($extensionRecord['installed'] ?? null)->toBeTrue();
});

it('opens primary extension settings through a direct settings link', function (): void {
    grantExtensionsPageAccess();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::forcePackageInstalled('vendor/local-extension');
    Permission::create(['name' => 'View:SettingsPage', 'guard_name' => 'web']);
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage', 'View:UpgradePage');
    CapellAdmin::registerExtensionPage('vendor/local-extension', SettingsPage::class);
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    $extensionRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'vendor/local-extension');

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionExists('viewExtensionDetails')
        ->mountTableAction('viewExtensionDetails', 'vendor/local-extension')
        ->assertMountedActionModalSee(SettingsPage::getUrl())
        ->assertMountedActionModalSee(UpgradePage::getUrl())
        ->unmountTableAction()
        ->assertTableActionHasUrl('openExtension', SettingsPage::getUrl(), record: 'vendor/local-extension');

    expect($extensionRecord['secondaryPages'] ?? [])->toHaveCount(1)
        ->and($extensionRecord['primaryUrl'] ?? null)->toBe(SettingsPage::getUrl())
        ->and($extensionRecord['secondaryPages'][0]['label'] ?? null)->toBe(__('capell-admin::navigation.upgrade'))
        ->and($extensionRecord['secondaryPages'][0]['url'] ?? null)->toBe(UpgradePage::getUrl());
});

it('opens package settings as a native extension management modal', function (): void {
    grantExtensionsPageManagementAccess();

    CapellCore::registerPackage(
        name: 'vendor/settings-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::forcePackageInstalled('vendor/settings-extension');

    app()->instance(AbstractPackageSettingsPageTestSettings::class, new AbstractPackageSettingsPageTestSettings([
        'headline' => 'Existing setting',
    ]));

    $settingsRegistry = resolve(SettingsSchemaRegistry::class);
    $settingsRegistry->registerSettingsClass('abstract-page-test', AbstractPackageSettingsPageTestSettings::class);
    $settingsRegistry->registerMetadata(new SettingsGroupMetadata(
        group: 'abstract-page-test',
        label: 'Extension settings',
        packageName: 'vendor/settings-extension',
    ));
    $settingsRegistry->register('abstract-page-test', AbstractPackageSettingsPageTestSchema::class);
    CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
        packageName: 'vendor/settings-extension',
        label: 'Extension settings',
        settingsGroup: 'abstract-page-test',
    ));

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionExists('manageExtension', fn (Action $action): bool => $action->getModalSubmitActionLabel() === __('capell-admin::button.settings.save')
            && $action->getModalCancelActionLabel() === __('capell-admin::button.cancel'), record: 'vendor/settings-extension')
        ->assertTableActionVisible('manageExtension', record: 'vendor/settings-extension')
        ->assertTableActionHidden('openExtension', record: 'vendor/settings-extension')
        ->mountTableAction('manageExtension', 'vendor/settings-extension')
        ->assertMountedActionModalSee('Extension settings')
        ->assertSchemaStateSet([
            'headline' => 'Existing setting',
        ])
        ->fillForm(['headline' => 'Updated setting'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified(__('capell-admin::message.settings_saved'));

    expect(AbstractPackageSettingsPageTestSettings::$savedValues['headline'] ?? null)->toBe('Updated setting');

    $extensionRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'vendor/settings-extension');

    expect($extensionRecord['primaryUrl'] ?? null)->toBeNull()
        ->and($extensionRecord['managementSurfaces'][0]['type'] ?? null)->toBe('settings')
        ->and($extensionRecord['managementSurfaces'][0]['settingsGroup'] ?? null)->toBe('abstract-page-test');
});

it('opens package settings through URL query parameters', function (): void {
    grantExtensionsPageManagementAccess();

    CapellCore::registerPackage(
        name: 'vendor/settings-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::forcePackageInstalled('vendor/settings-extension');

    app()->instance(AbstractPackageSettingsPageTestSettings::class, new AbstractPackageSettingsPageTestSettings([
        'headline' => 'Existing setting',
    ]));

    $settingsRegistry = resolve(SettingsSchemaRegistry::class);
    $settingsRegistry->registerSettingsClass('abstract-page-test', AbstractPackageSettingsPageTestSettings::class);
    $settingsRegistry->register('abstract-page-test', AbstractPackageSettingsPageTestSchema::class);
    CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
        packageName: 'vendor/settings-extension',
        label: 'Extension settings',
        settingsGroup: 'abstract-page-test',
    ));

    $component = Livewire::withQueryParams([
        'manage' => 'vendor/settings-extension',
        'surface' => 'abstract-page-test',
    ])
        ->test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertMountedActionModalSee('Extension settings')
        ->assertSchemaStateSet([
            'headline' => 'Existing setting',
        ]);

    $action = $component->instance()->getMountedAction();
    expect($action)->toBeInstanceOf(Action::class);
    assert($action instanceof Action);
    expect($action->getModalSubmitActionLabel())->toBe(__('capell-admin::button.settings.save'))
        ->and($action->getModalCancelActionLabel())->toBe(__('capell-admin::button.cancel'));

    $component->fillForm(['headline' => 'Saved through query parameters'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified(__('capell-admin::message.settings_saved'));

    expect(AbstractPackageSettingsPageTestSettings::$savedValues['headline'] ?? null)->toBe('Saved through query parameters');
});

function registerSettingsExtensionForPermissionTests(): void
{
    CapellCore::registerPackage(
        name: 'vendor/settings-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );
    CapellCore::forcePackageInstalled('vendor/settings-extension');

    AbstractPackageSettingsPageTestSettings::$savedValues = [];
    app()->instance(AbstractPackageSettingsPageTestSettings::class, new AbstractPackageSettingsPageTestSettings([
        'headline' => 'Existing setting',
    ]));

    $settingsRegistry = resolve(SettingsSchemaRegistry::class);
    $settingsRegistry->registerSettingsClass('abstract-page-test', AbstractPackageSettingsPageTestSettings::class);
    $settingsRegistry->register('abstract-page-test', AbstractPackageSettingsPageTestSchema::class);
    CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
        packageName: 'vendor/settings-extension',
        label: 'Extension settings',
        settingsGroup: 'abstract-page-test',
    ));
}

it('refuses to save extension settings from the table for a view-only user', function (): void {
    grantExtensionsPageViewOnlyAccess();
    registerSettingsExtensionForPermissionTests();

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->mountTableAction('manageExtension', 'vendor/settings-extension')
        ->fillForm(['headline' => 'Forged setting'])
        ->callMountedAction()
        ->assertNotNotified(__('capell-admin::message.settings_saved'));

    expect(AbstractPackageSettingsPageTestSettings::$savedValues)->toBe([]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertTableActionHidden('manageExtension', record: 'vendor/settings-extension');
});

it('refuses every extension lifecycle action to a view-only user, whichever way it is called', function (string $actionName, bool $installed): void {
    grantExtensionsPageViewOnlyAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(
        name: 'vendor/local-extension',
        path: extensionPackagePath(),
        version: '1.2.3',
    );

    if ($installed) {
        CapellCore::markPackageInstalled('vendor/local-extension');
    }

    if ($actionName === 'enableExtension') {
        DisablePackageAction::run(CapellCore::getPackage('vendor/local-extension'));
    }

    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    config()->set('capell.release_root_mode', 'mutable');
    config()->set('capell.server_side_tooling', true);

    $factory = Mockery::mock(ProcessFactoryInterface::class);
    $factory->shouldNotReceive('make');

    app()->instance(ProcessFactoryInterface::class, $factory);

    $stateBefore = extensionLifecycleState('vendor/local-extension');

    $component = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionHidden($actionName, record: 'vendor/local-extension')
        // The server-side gate must hold on its own, so a later change to the
        // action's visibility cannot reopen it.
        ->assertTableActionExists($actionName, fn (Action $action): bool => ! $action->isAuthorized(), record: 'vendor/local-extension');

    // A forged Livewire request mounts and runs the action by name, skipping
    // the rendered buttons entirely.
    $component
        ->call('mountAction', $actionName, [], ['table' => true, 'recordKey' => 'vendor/local-extension'])
        ->call('callMountedAction')
        ->assertNotDispatched('refresh-sidebar')
        ->assertNoRedirect();

    expect(extensionLifecycleState('vendor/local-extension'))->toBe($stateBefore);
})->with([
    'install' => ['installExtension', false],
    'enable' => ['enableExtension', true],
    'uninstall' => ['uninstallExtension', true],
    'delete' => ['deleteExtension', false],
    'manage settings' => ['manageExtension', true],
]);

it('refuses to save extension settings from the extensions page for a view-only user', function (): void {
    grantExtensionsPageViewOnlyAccess();
    registerSettingsExtensionForPermissionTests();

    Livewire::withQueryParams([
        'manage' => 'vendor/settings-extension',
        'surface' => 'abstract-page-test',
    ])
        ->test(ExtensionsPage::class)
        ->assertSuccessful()
        ->fillForm(['headline' => 'Forged setting'])
        ->callMountedAction()
        ->assertNotNotified(__('capell-admin::message.settings_saved'));

    expect(AbstractPackageSettingsPageTestSettings::$savedValues)->toBe([]);
});

it('does not expose settings management for extensions without a management page', function (): void {
    grantExtensionsPageAccess();
    fakeExtensionsPageComposerAvailability();

    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/settings-only-extension',
        surfaces: ['admin'],
        overrides: [
            'displayName' => 'Settings Only Extension',
            'description' => 'Settings are registered elsewhere.',
            'version' => '1.0.0',
            'database' => [
                'settings' => true,
            ],
            'settings' => [
                'Vendor\\SettingsOnly\\Settings',
            ],
        ],
    ));

    resolve(CapellPackageRegistry::class)->fill([
        $manifest->name => $manifest,
    ]);

    CapellCore::registerManifestPackage($manifest);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/settings-only-extension',
        'name' => 'Settings Only Extension',
        'description' => 'Settings are registered elsewhere.',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([
            'vendor/settings-only-extension',
        ])
        ->assertTableActionHidden('manageExtension', record: 'vendor/settings-only-extension');

    $extensionRecord = collect((new InstalledExtensionsFilamentWidget)->getExtensionsData())
        ->firstWhere('id', 'vendor/settings-only-extension');

    expect($extensionRecord['primaryUrl'] ?? null)->toBeNull()
        ->and($extensionRecord['secondaryPages'] ?? [])->toBe([]);
});

it('does not document extension authoring on the extensions page', function (): void {
    grantExtensionsPageAccess();

    Livewire::test(ExtensionsPage::class)
        ->assertSuccessful()
        ->assertDontSee('Need to add a capability? Create a Capell extension.')
        ->assertDontSee('https://docs.capell.app/packages/build-extension-end-to-end');
});

it('registers package owned extension pages without extension groups', function (): void {
    CapellAdmin::registerExtensionPage('vendor/local-extension', ExampleExtensionPage::class);
    CapellAdmin::registerExtensionPage('vendor/local-extension', PlainRegisteredExtensionPage::class);

    expect(CapellAdmin::getAdminSurfaceRegistry()->pages())->toContain(
        ExampleExtensionPage::class,
        PlainRegisteredExtensionPage::class,
    )
        ->and(ExampleExtensionPage::shouldRegisterNavigation())->toBeFalse()
        ->and(resolve(ExtensionPageRegistry::class)->get('vendor/local-extension'))->toBe(ExampleExtensionPage::class)
        ->and(collect(resolve(ExtensionPageRegistry::class)->entries())
            ->where('packageName', 'vendor/local-extension')
            ->values()
            ->all())->toBe([
                [
                    'packageName' => 'vendor/local-extension',
                    'page' => ExampleExtensionPage::class,
                ],
                [
                    'packageName' => 'vendor/local-extension',
                    'page' => PlainRegisteredExtensionPage::class,
                ],
            ]);
});

it('keeps extension page navigation out of the primary sidebar child items', function (): void {
    grantExtensionsPageAccess();

    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    $extensionNavigationItems = collect(CapellAdmin::getNavigationItems())
        ->filter(fn (NavigationItem $item): bool => $item->getParentItem() === ExtensionsPage::getNavigationLabel())
        ->values()
        ->all();

    expect($extensionNavigationItems)->toBe([]);
});

it('keeps the extensions hub free of sub navigation and moves sibling extension pages into header actions', function (): void {
    CapellAdmin::registerExtensionPage('vendor/local-extension', ExampleExtensionPage::class);
    CapellAdmin::registerExtensionPage('vendor/local-extension', PlainRegisteredExtensionPage::class);
    CapellAdmin::registerExtensionPage('vendor/analytics-suite', SettingsPage::class);

    $editor = Livewire::test(ExampleExtensionPage::class)
        ->assertSuccessful()
        ->assertActionExists('extensionPagePlainRegisteredExtension', fn (Action $action): bool => $action->getLabel() === PlainRegisteredExtensionPage::getNavigationLabel()
            && $action->getUrl() === PlainRegisteredExtensionPage::getNavigationUrl());
    $page = $editor->instance();
    $document = domXPath($editor->html());
    $header = domElement($document, '//*[contains(concat(" ", normalize-space(@class), " "), " fi-header-actions-ctn ")]');
    $links = domElements($document, './/a[@href]', $header);

    expect($links)->toHaveCount(1)
        ->and(domAttribute($links[0], 'href'))->toBe(PlainRegisteredExtensionPage::getNavigationUrl())
        ->and(trim(domText($links[0])))->toBe(PlainRegisteredExtensionPage::getNavigationLabel());

    expect($page->getBreadcrumbs())->toBe([
        ExtensionsPage::getUrl() => ExtensionsPage::getNavigationLabel(),
        ExampleExtensionPage::getNavigationLabel(),
    ])
        ->and(resolve(ExtensionPageRegistry::class)->pagesForPackage('vendor/local-extension'))->toBe([
            ExampleExtensionPage::class,
            PlainRegisteredExtensionPage::class,
        ])
        ->and(resolve(ExtensionPageRegistry::class)->packageNameForPage(ExampleExtensionPage::class))->toBe('vendor/local-extension');
});

it('does not suppress core page navigation when registering extension pages', function (): void {
    test()->actingAsAdmin();
    resolve(MetricCollectorRegistry::class)->register(SiteAdminMetricsTestCollector::class);

    CapellAdmin::registerExtensionPage('vendor/local-extension', PlainRegisteredExtensionPage::class);

    // The plain page inherits Filament's flag, so hiding it must leave that shared flag on.
    expect(resolve(ExtensionPageMenu::class)->hides(PlainRegisteredExtensionPage::class))->toBeTrue()
        ->and(PlainRegisteredExtensionPage::shouldRegisterNavigation())->toBeTrue()
        ->and(CapellDashboard::shouldRegisterNavigation())->toBeTrue()
        ->and(ExtensionsPage::shouldRegisterNavigation())->toBeTrue()
        ->and(ReportsPage::shouldRegisterNavigation())->toBeFalse()
        ->and(SecurityPage::shouldRegisterNavigation())->toBeFalse()
        ->and(SiteAdminMetricsPage::shouldRegisterNavigation())->toBeTrue()
        ->and(TranslationBoardPage::shouldRegisterNavigation())->toBeTrue();
});

it('keeps a clustered extension page in its cluster while hiding an unclustered one', function (): void {
    CapellAdmin::registerExtensionPage('vendor/clustered-extension', FixtureClusteredPage::class);
    CapellAdmin::registerExtensionPage('vendor/local-extension', PlainRegisteredExtensionPage::class);

    // The cluster opens its first visible tab; a hidden clustered page has no tab, so the cluster shows a blank page.
    expect(FixtureClusteredPage::shouldRegisterNavigation())->toBeTrue()
        ->and(resolve(ExtensionPageMenu::class)->hides(FixtureClusteredPage::class))->toBeFalse()
        ->and(resolve(ExtensionPageMenu::class)->hides(PlainRegisteredExtensionPage::class))->toBeTrue();
});

it('leaves the shared navigation flag alone when registering a clustered page that inherits it', function (): void {
    CapellAdmin::registerExtensionPage('vendor/clustered-extension', FixtureInheritingClusteredPage::class);

    // The fixture reads the flag every page that does not declare its own shares, so this is every such page's flag.
    expect(FixtureInheritingClusteredPage::shouldRegisterNavigation())->toBeTrue();
});

it('keeps every registered extension page for a package', function (): void {
    CapellAdmin::registerExtensionPage('vendor/local-extension', ExampleExtensionPage::class);
    CapellAdmin::registerExtensionPage('vendor/local-extension', PlainRegisteredExtensionPage::class);

    expect(resolve(ExtensionPageRegistry::class)->get('vendor/local-extension'))->toBe(ExampleExtensionPage::class)
        ->and(resolve(ExtensionPageRegistry::class)->all())->toContain(
            ExampleExtensionPage::class,
            PlainRegisteredExtensionPage::class,
        );
});

function bindSuccessfulExtensionsPageComposerRemoveProcess(string $packageName): void
{
    bindMixedExtensionsPageComposerRemoveProcesses([$packageName => true]);
}

function bindFailingExtensionsPageComposerRemoveProcess(string $packageName): void
{
    bindMixedExtensionsPageComposerRemoveProcesses([$packageName => false]);
}

/**
 * @param  array<string, bool>  $packageOutcomes
 */
function bindMixedExtensionsPageComposerRemoveProcesses(array $packageOutcomes): void
{
    $factory = Mockery::mock(ProcessFactoryInterface::class);

    $factory
        ->shouldReceive('make')
        ->with(Mockery::type('array'), Mockery::type('string'))
        ->times(count($packageOutcomes))
        ->andReturnUsing(function (array $command) use ($packageOutcomes): Process {
            $packageName = (string) ($command[2] ?? '');

            return extensionsPageComposerRemoveProcess($packageName, $packageOutcomes[$packageName] ?? false);
        });

    // The list of packages is built again after a removal, whether or not Composer succeeded, where it is cached.
    $rebuild = Mockery::mock(Process::class)->shouldIgnoreMissing();
    $rebuild->shouldReceive('getExitCode')->andReturn(0);

    $factory
        ->shouldReceive('make')
        ->with(Mockery::on(static fn (array $command): bool => in_array('capell:package-cache', $command, true)), Mockery::type('string'), Mockery::type('array'))
        ->times(File::exists(resolve(PackageCacheFreshness::class)->cachePath()) ? count($packageOutcomes) : 0)
        ->andReturn($rebuild);

    app()->instance(ProcessFactoryInterface::class, $factory);
}

function extensionsPageComposerRemoveProcess(string $packageName, bool $successful): Process
{
    $process = Mockery::mock(Process::class);

    $process
        ->shouldReceive('setEnv')
        ->with(Mockery::type('array'))
        ->andReturnSelf();

    $process
        ->shouldReceive('setTimeout')
        ->with(600)
        ->andReturnSelf();

    $process
        ->shouldReceive('run')
        ->andReturn(0);

    $process
        ->shouldReceive('getErrorOutput')
        ->andReturn($successful ? '' : sprintf('Could not remove %s', $packageName));

    $process
        ->shouldReceive('getOutput')
        ->andReturn(sprintf('Package %s removed', $packageName));

    $process
        ->shouldReceive('isSuccessful')
        ->andReturn($successful);

    return $process;
}

it('saves and reloads settings generated by the full scaffold through extension management', function (): void {
    grantExtensionsPageAccess();
    $directory = sys_get_temp_dir() . '/capell-generated-settings-' . bin2hex(random_bytes(6));
    ScaffoldPackageAction::run(new PackageScaffoldInputData(
        packageName: 'vendor/consumer-settings',
        namespace: 'Vendor\\ConsumerSettings',
        slug: 'consumer-settings',
        displayName: 'Consumer Settings',
        tier: 'free',
        targetPath: $directory,
        profile: PackageScaffoldProfile::Full,
        profilePackage: 'vendor/widget-host',
    ));
    require $directory . '/src/Settings/PackageSettings.php';
    require $directory . '/src/Providers/AdminServiceProvider.php';
    $settingsClass = 'Vendor\\ConsumerSettings\\Settings\\PackageSettings';
    throw_unless(is_subclass_of($settingsClass, Settings::class), RuntimeException::class, 'Generated settings must persist values.');
    throw_unless(is_a($settingsClass, SettingsContract::class, true), RuntimeException::class, 'Generated settings must implement the Capell settings contract.');
    $migrations = glob($directory . '/database/settings/*.php');
    throw_unless(is_array($migrations), RuntimeException::class, 'Settings migrations could not be read.');
    expect($migrations)->toHaveCount(1);
    foreach ($migrations as $migration) {
        (require $migration)->up();
    }

    CapellCore::registerPackage(name: 'vendor/consumer-settings', path: $directory, version: '1.0.0', setting: $settingsClass);
    $providerClass = 'Vendor\\ConsumerSettings\\Providers\\AdminServiceProvider';
    throw_unless(is_subclass_of($providerClass, ServiceProvider::class), RuntimeException::class, 'Generated provider must boot.');
    // The full profile requires the package it was built on, which the host has already installed.
    CapellCore::registerPackage(name: 'vendor/widget-host', version: '1.0.0');
    CapellCore::markPackageInstalled('vendor/widget-host');
    // The generated runtime provider extends Layout Builder, so register its settings here.
    resolve(PackageSurfaceRegistrar::class)->settingsClass($settingsClass::group(), $settingsClass);
    // Loaded before enablement, the generated Admin provider must offer its own management surface once enabled.
    app()->register($providerClass);
    EnablePackageAction::run(CapellCore::getPackage('vendor/consumer-settings'));

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertTableActionVisible('manageExtension', 'vendor/consumer-settings')
        ->mountTableAction('manageExtension', 'vendor/consumer-settings')
        ->assertSchemaStateSet(['public_label' => ''])
        ->fillForm(['public_label' => 'Persisted label'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    app()->forgetInstance($settingsClass);
    expect(resolve($settingsClass)->toArray()['public_label'])->toBe('Persisted label');
    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->mountTableAction('manageExtension', 'vendor/consumer-settings')
        ->assertSchemaStateSet(['public_label' => 'Persisted label']);
});

it('explains why an installed extension needs attention and stays quiet about notices', function (): void {
    grantExtensionsPageAccess();
    fakeExtensionsPageComposerAvailability();

    $manifests = collect(['vendor/warned-extension' => 'Warned Extension', 'vendor/noticed-extension' => 'Noticed Extension'])
        ->mapWithKeys(fn (string $displayName, string $name): array => [$name => CapellManifestData::fromArray(capellManifestV3Array(
            name: $name,
            overrides: ['displayName' => $displayName, 'version' => '1.0.0'],
        ))]);

    resolve(CapellPackageRegistry::class)->fill($manifests->all());

    foreach ($manifests as $name => $manifest) {
        CapellCore::registerManifestPackage($manifest);
        CapellExtension::query()->create([
            'composer_name' => $name,
            'name' => $manifest->displayName,
            'version' => '1.0.0',
            'status' => ExtensionStatusEnum::Enabled,
            'installed_at' => now(),
        ]);
    }

    foreach (['vendor/warned-extension' => ExtensionHealthAlertSeverity::Warning, 'vendor/noticed-extension' => ExtensionHealthAlertSeverity::Info] as $name => $severity) {
        ExtensionHealthAlert::query()->create([
            'alert_id' => $name . '-alert',
            'source' => 'marketplace',
            'composer_name' => $name,
            'severity' => $severity,
            'category' => ExtensionHealthAlertCategory::Security,
            'title' => $name === 'vendor/warned-extension' ? 'Certificate expires soon' : 'Notice',
            'message' => 'The certificate needs renewal.',
            'required_action' => $name === 'vendor/warned-extension' ? 'Renew the certificate in settings.' : 'none',
            'runtime_disabled' => false,
            'protected_actions_blocked' => false,
            'issued_at' => now(),
            'signature' => 'test-signature',
        ]);
    }

    $html = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertSee('Warned Extension')
        ->assertSee('Noticed Extension')
        ->assertSee(__('capell-admin::generic.extension_attention_reason_warning_alert'))
        ->html();

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->mountTableAction('viewExtensionDetails', 'vendor/warned-extension')
        ->assertMountedActionModalSee('Certificate expires soon')
        ->assertMountedActionModalSee('The certificate needs renewal.')
        ->assertMountedActionModalSee('Renew the certificate in settings.');

    expect(substr_count($html, 'data-extension-attention'))->toBe(1);
});

it('does not display an urgent health badge for an advisory without an action', function (): void {
    $html = view('capell-admin::filament.pages.extensions.extension-row', [
        'record' => ['label' => 'Advisory', 'packageName' => 'vendor/advisory', 'installed' => true, 'healthState' => 'warning', 'needsAttention' => false],
    ])->render();

    expect(domElement(domXPath($html), '//*[@data-extension-row]')->getAttribute('data-extension-status'))->toBe('active')
        ->and($html)->not->toContain('data-extension-attention');
});

it('names what must be installed first on an extension that has no Install button yet', function (): void {
    grantExtensionsPageAccess();
    CapellCore::registerPackage('vendor/parent-look', path: __DIR__);
    CapellCore::registerPackage('vendor/child-look', path: __DIR__);
    CapellCore::getPackage('vendor/parent-look')->shortName = 'Parent Look';
    CapellCore::getPackage('vendor/child-look')->requirements = ['capell-app/core', 'vendor/parent-look'];

    $row = fn (): string => view('capell-admin::filament.pages.extensions.extension-row', [
        'record' => ['label' => 'Child Look', 'packageName' => 'vendor/child-look', 'installed' => false],
    ])->render();

    expect(domElement(domXPath($row()), '//*[@data-extension-install-first]')->textContent)
        ->toContain('Install or enable first: Parent Look');

    CapellCore::forcePackageInstalled('vendor/parent-look');

    expect($row())->not->toContain('data-extension-install-first');
});

it('shows an extension row group in plain words with capitals for acronyms', function (string $group, string $shown): void {
    $html = view('capell-admin::filament.pages.extensions.extension-row', [
        'record' => ['label' => 'Example', 'packageName' => 'vendor/example', 'version' => '1.0.0', 'installed' => true, 'productGroup' => $group],
    ])->render();

    expect(domElement(domXPath($html), '//*[@data-extension-row]')->textContent)
        ->toContain($shown)
        ->not->toContain($group)
        ->not->toContain('Capell Ai');
})->with([
    'ai' => ['capell-ai', 'AI'],
    'seo' => ['Capell Search & Seo', 'Search & SEO'],
    'crm' => ['Capell Engagement & Crm', 'Engagement & CRM'],
    'plain' => ['Capell Publishing', 'Publishing'],
]);

it('gives each extension row one status, most urgent first, and keeps updates separate from faults', function (array $record, string $status, bool $showsUpdate): void {
    $html = view('capell-admin::filament.pages.extensions.extension-row', [
        'record' => ['label' => 'Example', 'packageName' => 'vendor/example', 'version' => '1.0.0', ...$record],
    ])->render();
    $page = domXPath($html);

    expect(domElement($page, '//*[@data-extension-row]')->getAttribute('data-extension-status'))->toBe($status)
        ->and(domCount($page, '//*[@data-extension-status-badge]'))->toBe(1)
        ->and(domElement($page, '//*[@data-extension-status-badge]')->textContent)->toContain(match ($status) {
            'not_installed' => __('capell-admin::generic.extension_status_not_installed'),
            'blocked' => __('capell-admin::generic.extension_status_blocked'),
            'needs_attention' => __('capell-admin::generic.extension_status_needs_attention'),
            'disabled' => __('capell-admin::generic.extension_status_disabled'),
            default => __('capell-admin::generic.extension_status_active'),
        })
        ->and(domCount($page, '//*[@data-extension-update-badge]'))->toBe($showsUpdate ? 1 : 0);
})->with([
    'not installed' => [['installed' => false], 'not_installed', false],
    'blocked outranks attention' => [['installed' => true, 'blocked' => true, 'needsAttention' => true], 'blocked', false],
    'needs attention' => [['installed' => true, 'needsAttention' => true, 'attentionReasons' => ['Run the migrations.']], 'needs_attention', false],
    'disabled' => [['installed' => true, 'enabled' => false], 'disabled', false],
    'update only is still active' => [['installed' => true, 'updateAvailable' => true, 'latestVersion' => '1.1.0'], 'active', true],
]);

it('puts every installed extension command in one Manage menu', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();
    Permission::create(['name' => 'View:UpgradePage', 'guard_name' => 'web']);
    test()->authenticatedUser()->givePermissionTo('View:UpgradePage');

    CapellCore::registerPackage(name: 'vendor/local-extension', path: extensionPackagePath(), version: '1.2.3');
    CapellCore::markPackageInstalled('vendor/local-extension');
    CapellAdmin::registerExtensionPage('vendor/local-extension', UpgradePage::class);

    $table = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertSuccessful()
        ->assertTableActionVisible('uninstallExtension', record: 'vendor/local-extension')
        ->instance()
        ->getTable();

    $topLevel = collect($table->getRecordActions())
        ->map(fn (mixed $action): string => $action instanceof ActionGroup ? 'group' : $action->getName())
        ->values()
        ->all();
    $group = collect($table->getRecordActions())->first(fn (mixed $action): bool => $action instanceof ActionGroup);

    // getActions() applies the menu's own view, as rendering does; an explicit
    // button() on an item would still override it.
    $menuItemsShownAsButtons = [];

    foreach ($group->getActions() as $menuItem) {
        if ($menuItem instanceof Action && $menuItem->isButton()) {
            $menuItemsShownAsButtons[] = $menuItem->getName();
        }
    }

    expect($topLevel)->toBe(['installExtension', 'group'])
        ->and($group->getLabel())->toBe(__('capell-admin::button.manage_extension_menu'))
        ->and(array_keys($group->getFlatActions()))->toContain('manageExtension', 'openExtension', 'viewExtensionDetails', 'fixMissingTables', 'enableExtension', 'uninstallExtension', 'deleteExtension')
        ->and(array_values(array_intersect($menuItemsShownAsButtons, ['enableExtension', 'uninstallExtension', 'deleteExtension'])))->toBe([]);

    // A plain danger menu item behind a confirmation, not a solid button. Read
    // the rendered menu: a grouped action takes its menu-item look from the
    // group that renders it, so an action resolved on its own still reports
    // Filament's default button view.
    $widget = Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->assertTableActionExists(
            'uninstallExtension',
            fn (Action $action): bool => $action->getColor() === 'danger' && $action->isConfirmationRequired(),
            record: 'vendor/local-extension',
        );
    $uninstallMenuItem = domElement(
        domXPath($widget->html()),
        "//button[@*[name()='wire:click'][contains(., \"mountAction('uninstallExtension'\") and contains(., 'local-extension')]]",
    );
    $uninstallMenuItemClasses = preg_split('/\s+/', domAttribute($uninstallMenuItem, 'class'), flags: PREG_SPLIT_NO_EMPTY);

    expect($uninstallMenuItemClasses)->toContain('fi-dropdown-list-item', 'fi-color-danger')
        ->not->toContain('fi-btn');
});

it('explains a domain mismatch and how to restore the extension in its details', function (): void {
    $html = view('capell-admin::filament.pages.extensions.extension-details', [
        'record' => ['packageName' => 'vendor/paid', 'runtimeStatus' => 'domain_mismatch', 'runtimeAllowed' => false],
    ])->render();

    expect($html)->toContain('The activation is for a different domain. Update the domain in Marketplace and refresh the activation.');
});

it('gives relevant recovery advice for blocked extension causes', function (string $status, string $expected): void {
    $html = view('capell-admin::filament.pages.extensions.extension-details', [
        'record' => ['packageName' => 'vendor/example', 'runtimeStatus' => $status, 'runtimeAllowed' => false],
    ])->render();

    expect($html)->toContain($expected)
        ->not->toContain('Check its licence and activation in Marketplace');
})->with([
    'missing Composer package' => ['composer_missing', 'Check the Composer installation'],
    'Composer version mismatch' => ['version_mismatch', 'Check the Composer installation'],
    'unknown cause' => ['unexpected_failure', 'Contact the extension&#039;s publisher'],
]);

it('opens the details panel when the extension name is clicked', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(name: 'vendor/clickable-extension', path: extensionPackagePath(), version: '1.0.0', description: 'Clickable description');
    CapellCore::markPackageInstalled('vendor/clickable-extension');
    CapellAdmin::registerExtensionPage('vendor/clickable-extension', UpgradePage::class);

    $html = Livewire::test(ExtensionsPage::class)->html();

    expect($html)->toContain('data-extension-details-link')
        // The image and the name both open the details. The row itself is not a
        // button, because buttons cannot nest and the name already is one.
        ->and(substr_count($html, "mountTableAction('viewExtensionDetails', 'vendor\\/clickable-extension')"))->toBe(2)
        ->and($html)->not->toContain('fi-clickable');

    Livewire::test(ExtensionsPage::class)
        ->mountTableAction('viewExtensionDetails', 'vendor/clickable-extension')
        ->assertMountedActionModalSee('Clickable description')
        ->assertMountedActionModalSee(__('capell-admin::generic.extension_details_status'));
});

it('shows the command to create missing tables, with a copy button, when the admin cannot run server commands', function (): void {
    grantExtensionsPageManagementAccess();
    config()->set('capell.server_side_tooling', false);

    $record = ['packageName' => 'vendor/needs-tables', 'label' => 'Needs Tables', 'installed' => true, 'missingRequiredTables' => ['needs_tables_rows'], 'attentionReasons' => [__('capell-admin::generic.extension_attention_reason_missing_tables')], 'needsAttention' => true];

    $row = view('capell-admin::filament.pages.extensions.extension-row', ['record' => $record])->render();

    expect($row)->toContain('data-extension-fix-tables')
        ->toContain(__('capell-admin::button.how_to_fix'))
        ->not->toContain(__('capell-admin::button.run_migrations'));

    $action = FixMissingTablesAction::make()->record($record);

    expect($action->isVisible())->toBeTrue()
        ->and($action->getModalDescription())->toBe(__('capell-admin::generic.extension_missing_tables_run_on_server'));

    $healthy = view('capell-admin::filament.pages.extensions.extension-row', ['record' => [...$record, 'missingRequiredTables' => [], 'attentionReasons' => []]])->render();

    expect($healthy)->not->toContain('data-extension-fix-tables');
});

it('offers to run the migrations from the admin when the site allows server commands', function (): void {
    grantExtensionsPageManagementAccess();
    config()->set('capell.server_side_tooling', true);

    $record = ['packageName' => 'vendor/needs-tables', 'label' => 'Needs Tables', 'installed' => true, 'missingRequiredTables' => ['needs_tables_rows'], 'attentionReasons' => ['x']];

    expect(view('capell-admin::filament.pages.extensions.extension-row', ['record' => $record])->render())
        ->toContain(__('capell-admin::button.run_migrations'));

    // The console kernel is final in Testbench, so the contract is mocked instead.
    $artisan = Mockery::mock(ConsoleKernel::class);
    $artisan->shouldReceive('call')->once()->with('migrate', ['--force' => true])->andReturn(0);
    app()->instance(ConsoleKernel::class, $artisan);

    expect(RunPendingMigrationsAction::run())->toBeNull();

    config()->set('capell.server_side_tooling', false);

    expect(RunPendingMigrationsAction::run())->toBe(__('capell-admin::message.extension_migrations_not_allowed'));
});

it('does not run leftover copies of the host permission migrations from the admin on an embedded install', function (InstallMode $mode): void {
    config(['capell.server_side_tooling' => true, 'capell.install.mode' => $mode->value]);
    $leftover = InstallMode::HOST_PERMISSION_MIGRATIONS[2];
    $directory = sys_get_temp_dir() . '/capell-admin-leftovers-' . bin2hex(random_bytes(8));
    $original = database_path();
    File::ensureDirectoryExists($directory . '/migrations');
    foreach ([$leftover, '2099_01_01_000001_ordinary'] as $name) {
        File::put($directory . '/migrations/' . $name . '.php', '<?php');
    }

    app()->useDatabasePath($directory);
    $artisan = Mockery::mock(ConsoleKernel::class);
    $artisan->shouldReceive('call')->once()->withArgs(function (string $command, array $parameters) use ($mode, $directory, $leftover): bool {
        if ($mode === InstallMode::Standalone) {
            return $command === 'migrate' && $parameters === ['--force' => true];
        }

        return $command === 'migrate' && $parameters['--realpath'] === true
            && in_array($directory . '/migrations/2099_01_01_000001_ordinary.php', $parameters['--path'], true)
            && ! in_array($directory . '/migrations/' . $leftover . '.php', $parameters['--path'], true);
    })->andReturn(0);
    app()->instance(ConsoleKernel::class, $artisan);

    try {
        expect(RunPendingMigrationsAction::run())->toBeNull();
    } finally {
        app()->useDatabasePath($original);
        File::deleteDirectory($directory);
    }
})->with(['embedded' => InstallMode::Embedded, 'standalone' => InstallMode::Standalone]);

it('links an installed extension to the admin screens it adds, with what each is for', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    // A package whose own code holds a registered admin resource.
    $resourceFile = new ReflectionClass(RoleResource::class)->getFileName();
    assert(is_string($resourceFile));
    CapellCore::registerPackage(name: 'vendor/roles-extension', path: dirname($resourceFile), version: '2.1.0');
    CapellCore::markPackageInstalled('vendor/roles-extension');
    CapellAdmin::registerExtensionPage('vendor/roles-extension', UpgradePage::class);

    $record = collect(resolve(ExtensionsPage::class)->getExtensionsData())->firstWhere('packageName', 'vendor/roles-extension');
    assert(is_array($record));
    $links = ResolveExtensionAdminLinksAction::run($record);
    $roleLink = collect($links)->firstWhere('url', RoleResource::getUrl());

    expect($roleLink)->toBeArray()
        ->and($roleLink['description'] ?? null)
        ->toBe(__('capell-admin::generic.extension_link_resource', ['items' => Str::lower(RoleResource::getPluralModelLabel())]));

    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $record, 'adminLinks' => $links])->render();

    expect($html)->toContain('data-extension-admin-link')
        ->toContain(e(RoleResource::getUrl()))
        ->toContain(__('capell-admin::generic.extension_details_adds'))
        ->toContain(__('capell-admin::generic.extension_details_free'))
        ->toContain('2.1.0');
});

it('does not claim the whole admin for a package registered at or above the app root', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    // A folder that holds both the application and Admin's own resources would
    // otherwise match every screen in the panel.
    $resourceFile = new ReflectionClass(RoleResource::class)->getFileName();
    assert(is_string($resourceFile));
    $sharedRoot = (string) realpath(base_path());
    $resourcePath = (string) realpath($resourceFile);
    while ($sharedRoot !== dirname($sharedRoot) && ! str_starts_with($resourcePath, $sharedRoot . DIRECTORY_SEPARATOR)) {
        $sharedRoot = dirname($sharedRoot);
    }

    CapellCore::registerPackage(name: 'vendor/app-root-extension', path: $sharedRoot, version: '1.0.0');

    // The record is built directly: the page lists only packages with a manifest.
    $record = ['packageName' => 'vendor/app-root-extension', 'label' => 'App Root Extension', 'installed' => true];

    expect(collect(ResolveExtensionAdminLinksAction::run($record))->pluck('url')->all())
        ->not->toContain(RoleResource::getUrl());
});

it('does not list a registered extension page a second time among the screens a package adds', function (): void {
    grantExtensionsPageAccess();
    $pageFile = new ReflectionClass(SettingsPage::class)->getFileName();
    assert(is_string($pageFile));
    CapellCore::registerPackage(name: 'vendor/settings-page', path: dirname($pageFile), version: '1.0.0');
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');
    // The extension's own record already links to its registered page.
    $record = ['packageName' => 'vendor/settings-page', 'label' => 'Settings page', 'installed' => true];
    $urls = fn (): array => array_column(ResolveExtensionAdminLinksAction::run($record), 'url');

    expect($urls())->toContain(SettingsPage::getUrl());

    CapellAdmin::registerExtensionPage('vendor/settings-page', SettingsPage::class);

    expect($urls())->not->toContain(SettingsPage::getUrl());
});

it('shows an uninstalled extension without admin links and offers to install it', function (): void {
    grantExtensionsPageManagementAccess();
    fakeExtensionsPageComposerAvailability();

    CapellCore::registerPackage(name: 'vendor/not-yet', path: extensionPackagePath(), version: '1.0.0', description: 'Not yet installed');
    CapellAdmin::registerExtensionPage('vendor/not-yet', UpgradePage::class);

    $record = collect(resolve(ExtensionsPage::class)->getExtensionsData())->firstWhere('packageName', 'vendor/not-yet');
    assert(is_array($record));

    expect(ResolveExtensionAdminLinksAction::run($record))->toBe([]);

    $html = view('capell-admin::filament.pages.extensions.extension-details', ['record' => $record, 'adminLinks' => []])->render();

    expect($html)->toContain(__('capell-admin::generic.extension_status_not_installed'))
        ->not->toContain('data-extension-details-links');

    // The page opens on Added; an extension not yet added is under Available.
    Livewire::test(ExtensionsPage::class)
        ->set('activeTab', 'uninstalled')
        ->mountTableAction('viewExtensionDetails', 'vendor/not-yet')
        ->assertMountedActionModalSee(__('capell-admin::button.install_extension'));
});

it('groups the Extensions dashboard widgets into sections when customising it', function (): void {
    grantExtensionsPageAccess();
    Permission::findOrCreate('View:SettingsPage', 'web');
    test()->authenticatedUser()->givePermissionTo('View:SettingsPage');

    $page = Livewire::test(ExtensionsPage::class)
        ->mountAction('customiseExtensionsDashboard')
        ->assertSee(__('capell-admin::dashboard.section_health'));

    $layout = array_map(array_values(...), $page->get('mountedActions.0.data.widget_layout'));

    expect(array_column($layout['health'], 'key'))->toBe(['extensions.health'])
        ->and(array_column($layout['content'], 'key'))->toContain('extensions.installed');

    $page->callMountedAction()->assertHasNoActionErrors();

    $order = AdminSettings::instance()->refresh()->widget_order;
    foreach ($layout['content'] as $item) {
        expect($order['extensions.health'])->toBeGreaterThan($order[$item['key']]);
    }
});

it('shows an installed extension card group in plain words in the heading and the tags', function (): void {
    $html = view('capell-admin::filament.pages.extensions.extension-card', [
        'record' => ['label' => 'Example', 'packageName' => 'vendor/example', 'version' => '1.0.0', 'installed' => true, 'productGroup' => 'Capell AI'],
    ])->render();

    expect(strip_tags($html))
        ->toContain('AI')
        ->not->toContain('Capell Ai')
        ->not->toContain('Capell AI')
        ->not->toContain('A I');
});

it('names product groups in plain words in the extensions filter and its indicator', function (): void {
    grantExtensionsPageAccess();

    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/ai-helper',
        surfaces: ['admin'],
        overrides: ['displayName' => 'Helper', 'product' => ['group' => 'Capell AI', 'tier' => 'free', 'bundle' => 'ai']],
    ), sys_get_temp_dir());
    resolve(CapellPackageRegistry::class)->fill([$manifest->name => $manifest]);
    CapellCore::registerManifestPackage($manifest);
    CapellExtension::query()->create([
        'composer_name' => 'vendor/ai-helper',
        'name' => 'Helper',
        'version' => '1.0.0',
        'status' => ExtensionStatusEnum::Enabled,
        'installed_at' => now(),
    ]);

    Livewire::test(InstalledExtensionsFilamentWidget::class)
        ->filterTable('extension_filters', ['tag' => 'Capell AI'])
        ->assertCanSeeTableRecords(['vendor/ai-helper'])
        ->assertSee(__('capell-admin::filter.product_group') . ': AI')
        ->assertSeeHtmlInOrder(['value="Capell AI"', '>', 'AI']);
});
