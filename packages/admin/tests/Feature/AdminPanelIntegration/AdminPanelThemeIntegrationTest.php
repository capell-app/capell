<?php

declare(strict_types=1);

use Capell\Admin\Actions\AdminPanelIntegration\DiscoverFilamentPanelsAction;
use Capell\Admin\Actions\AdminPanelIntegration\IntegrateCapellAdminPanelAction;
use Capell\Admin\Data\AdminPanelIntegration\AdminPanelChangeResultData;
use Capell\Admin\Data\AdminPanelIntegration\AdminPanelSetupOptionsData;
use Capell\Admin\Data\AdminPanelIntegration\AdminPanelSetupResultData;
use Capell\Admin\Enums\AdminPanelChangeStatus;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Http\Middleware\SetSitePermissionScope;
use Capell\Admin\Support\AdminPanelIntegration\AdminPanelProviderEditor;
use Capell\Core\Actions\Install\InstallFilamentPanelAction;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Tests\Support\GeneratedPanelProvider;
use Capell\Tests\Support\GeneratedPhpFixture;
use Filament\Http\Middleware\Authenticate;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Theme;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->originalBasePath = app()->basePath();
    $this->temporaryBasePath = sys_get_temp_dir() . '/capell-panel-theme-' . bin2hex(random_bytes(8));
    File::ensureDirectoryExists($this->temporaryBasePath);
    app()->setBasePath($this->temporaryBasePath);
});

afterEach(function (): void {
    app()->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->temporaryBasePath);
});

it('themes only the adopted integration target with a different id', function (): void {
    $host = app_path('Providers/Filament/FirstHostPanelProvider.php');
    $selected = app_path('Providers/Filament/SelectedPanelProvider.php');
    File::ensureDirectoryExists(dirname($host));
    $source = '<?php namespace App\\Providers\\Filament; class %s extends \\Filament\\PanelProvider { #[\\Override] public function panel(\\Filament\\Panel $panel): \\Filament\\Panel { return $panel->id("%s")->colors(["primary" => "amber"]); } }';
    File::put($host, sprintf($source, 'FirstHostPanelProvider', 'host'));
    File::put($selected, sprintf($source, 'SelectedPanelProvider', 'workspace'));
    $hostBytes = File::get($host);
    $selectedBytes = File::get($selected);

    InstallFilamentPanelAction::run(new NullProgressReporter);
    expect(File::get($host))->toBe($hostBytes)
        ->and(File::get($selected))->toBe($selectedBytes);
    $options = new AdminPanelSetupOptionsData(panelPath: 'workspace', addColors: false, addWidgets: false, addNavigation: false, createBackup: false);
    $result = IntegrateCapellAdminPanelAction::run($options);
    expect($result->hasFailures())->toBeFalse()
        ->and($result->panelPath)->toBe(realpath($selected));
    $configured = File::get($selected);
    IntegrateCapellAdminPanelAction::run($options);
    InstallFilamentPanelAction::run(new NullProgressReporter);
    $panel = GeneratedPhpFixture::load($selected, PanelProvider::class, app())->panel(Panel::make());
    expect($panel->getViteTheme())->toBe('resources/css/filament/admin/theme.css')
        ->and($panel->getColors()['primary'])->toBe('amber')
        ->and(File::get($selected))->toBe($configured)
        ->and(File::get($host))->toBe($hostBytes)
        ->and(File::exists(resource_path('css/filament/admin/theme.css')))->toBeTrue();
});

it('preserves the adopted providers custom theme across repeated integration', function (string $method): void {
    $path = app_path('Providers/Filament/CustomPanelProvider.php');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, '<?php namespace App\\Providers\\Filament; class CustomPanelProvider extends \\Filament\\PanelProvider { #[\\Override] public function panel(\\Filament\\Panel $panel): \\Filament\\Panel { return $panel->id("workspace")->' . $method . '("custom.css"); } }');
    $options = new AdminPanelSetupOptionsData(panelPath: 'workspace', addColors: false, addWidgets: false, addNavigation: false, createBackup: false);

    expect(IntegrateCapellAdminPanelAction::run($options)->hasFailures())->toBeFalse();
    $configured = File::get($path);
    expect(IntegrateCapellAdminPanelAction::run($options)->hasFailures())->toBeFalse();
    $panel = GeneratedPhpFixture::load($path, PanelProvider::class, app())->panel(Panel::make());
    $theme = $panel->getTheme();
    expect($method === 'viteTheme' ? $panel->getViteTheme() : ($theme instanceof Theme ? $theme->getPath() : null))->toBe('custom.css')
        ->and(File::get($path))->toBe($configured)
        ->and(File::exists(resource_path('css/filament/admin/theme.css')))->toBeFalse();
})->with(['viteTheme', 'theme']);

it('does not theme or change the selected provider in integration preview', function (): void {
    $path = app_path('Providers/Filament/PreviewPanelProvider.php');
    $source = '<?php namespace App\\Providers\\Filament; class PreviewPanelProvider { public function panel($panel) { return $panel->id("workspace"); } }';
    File::ensureDirectoryExists(dirname($path));
    File::put($path, $source);
    $result = IntegrateCapellAdminPanelAction::run(new AdminPanelSetupOptionsData(panelPath: 'workspace', preview: true));

    expect($result->hasFailures())->toBeFalse()
        ->and(File::get($path))->toBe($source)
        ->and(File::exists(resource_path('css/filament/admin/theme.css')))->toBeFalse();
});

it('creates a missing stylesheet for an adopted default theme without rewriting the provider again', function (): void {
    $path = app_path('Providers/Filament/AdoptedDefaultPanelProvider.php');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, '<?php namespace App\\Providers\\Filament; class AdoptedDefaultPanelProvider { public function panel($panel) { return $panel->id("workspace")->viteTheme("resources/css/filament/admin/theme.css"); } }');
    $options = new AdminPanelSetupOptionsData(panelPath: 'workspace', addColors: false, addWidgets: false, addNavigation: false, createBackup: false);

    expect(IntegrateCapellAdminPanelAction::run($options)->hasFailures())->toBeFalse()
        ->and(resource_path('css/filament/admin/theme.css'))->toBeFile();
    $integrated = File::get($path);
    File::delete(resource_path('css/filament/admin/theme.css'));
    expect(IntegrateCapellAdminPanelAction::run($options)->hasFailures())->toBeFalse()
        ->and(File::get($path))->toBe($integrated)
        ->and(resource_path('css/filament/admin/theme.css'))->toBeFile();
});

it('preserves scaffold ownership across adoption editor saves before theming resumes', function (): void {
    $path = app_path('Providers/Filament/WorkspacePanelProvider.php');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, '<?php namespace App\\Providers\\Filament; class WorkspacePanelProvider { public function panel($panel) { return $panel->id("workspace"); } }');
    InstallRunState::recordScaffoldedPanelProviders([$path]);
    $editor = new AdminPanelProviderEditor($path);
    $editor->addColors();
    $editor->addPlugin([]);
    $editor->save();

    expect(InstallRunState::scaffoldedPanelProviders())->toContain('app/Providers/Filament/WorkspacePanelProvider.php');
    InstallFilamentPanelAction::run(new NullProgressReporter);
    expect(resource_path('css/filament/admin/theme.css'))->toBeFile();
    $configured = File::get($path);
    IntegrateCapellAdminPanelAction::run(new AdminPanelSetupOptionsData(createBackup: false));
    $integrated = File::get($path);
    expect($integrated)->not->toBe($configured);
    InstallFilamentPanelAction::run(new NullProgressReporter);
    expect(File::get($path))->toBe($integrated);
});

it('refuses to overwrite a host replacement made after the adoption editor read the provider', function (): void {
    $path = app_path('Providers/Filament/WorkspacePanelProvider.php');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, '<?php class WorkspacePanelProvider { public function panel($panel) { return $panel->id("workspace"); } }');
    InstallRunState::recordScaffoldedPanelProviders([$path]);
    $editor = new AdminPanelProviderEditor($path);
    $editor->addColors();

    $replacement = '<?php class WorkspacePanelProvider { public function panel($panel) { return $panel->id("host"); } }';
    File::put($path, $replacement);

    expect(fn () => $editor->save())->toThrow(RuntimeException::class);
    InstallFilamentPanelAction::run(new NullProgressReporter);
    expect(File::get($path))->toBe($replacement)
        ->and(InstallRunState::scaffoldedPanelProviders())->toBe([])
        ->and(File::exists(resource_path('css/filament/admin/theme.css')))->toBeFalse();
});

it('honours a declined installer theme prompt when integration runs during an install', function (): void {
    $path = app_path('Providers/Filament/WorkspacePanelProvider.php');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, '<?php namespace App\\Providers\\Filament; class WorkspacePanelProvider extends \\Filament\\PanelProvider { #[\\Override] public function panel(\\Filament\\Panel $panel): \\Filament\\Panel { return $panel->id("workspace"); } }');
    InstallRunState::rememberPanelThemeDecision($path, accepted: false);
    $options = new AdminPanelSetupOptionsData(panelPath: 'workspace', addColors: false, addWidgets: false, addNavigation: false, createBackup: false);

    expect(IntegrateCapellAdminPanelAction::run($options)->hasFailures())->toBeFalse()
        ->and(GeneratedPhpFixture::load($path, PanelProvider::class, app())->panel(Panel::make())->getViteTheme())->toBeNull()
        ->and(File::exists(resource_path('css/filament/admin/theme.css')))->toBeFalse();
});

it("reads a panel's settings without its comments", function (string $body): void {
    $path = panelWithSettings($body);
    $options = new AdminPanelSetupOptionsData(panelPath: 'admin', createBackup: false);

    $result = IntegrateCapellAdminPanelAction::run($options);
    $panel = GeneratedPanelProvider::load($path);

    expect(changeStatuses($result))->not->toContain(AdminPanelChangeStatus::Manual)
        ->and(changeStatuses($result))->not->toContain(AdminPanelChangeStatus::Failed)
        ->and($panel->hasPlugin('capell-admin'))->toBeTrue()
        ->and($panel->getAuthMiddleware())->toContain(Authenticate::class, SetSitePermissionScope::class)
        ->and($panel->getPages())->toContain(CapellDashboard::class)
        ->and($panel->getWidgets())->toContain(...CapellAdmin::getWidgets())
        ->and($panel->getNavigationItems())->toHaveSameSize(CapellAdmin::getNavigationItems())
        ->and($panel->getNavigationGroups())->toHaveSameSize(CapellAdmin::getNavigationGroups());

    $configured = File::get($path);

    expect(changeStatuses(IntegrateCapellAdminPanelAction::run($options)))->each->toBe(AdminPanelChangeStatus::AlreadyApplied)
        ->and(File::get($path))->toBe($configured);
})->with([
    'a note above the settings' => [<<<'PHP'
        // CapellAdminPlugin, SetSitePermissionScope::class, CapellDashboard::class, CapellAdmin::getWidgets(),
        // CapellAdmin::getNavigationItems() and CapellAdmin::getNavigationGroups()
        return $panel->id('admin')->path('admin');
        PHP],
    'lines among the settings' => [<<<'PHP'
        return $panel
            ->id('admin')
            // ->plugin(CapellAdminPlugin::make()->discoverConfigurators(in: app_path('Filament'), for: 'App'))
            # ->navigationItems(CapellAdmin::make()->getNavigationItems())
            /* ->navigationItems(CapellAdmin::getNavigationItems())->navigationGroups(CapellAdmin::getNavigationGroups()) */
            ->pages([
                // CapellDashboard::class,
                Dashboard::class,
            ])
            ->widgets([
                AccountWidget::class,
                // ...CapellAdmin::getWidgets(),
            ])
            ->authMiddleware([
                Authenticate::class,
                // SetSitePermissionScope::class,
            ])
            // ->authMiddleware([SetSitePermissionScope::class], isPersistent: true)
            ;
        PHP],
]);

it("reads a panel's settings without its comments, also beside code of its own", function (string $body, string $change): void {
    $path = panelWithSettings($body);

    $result = IntegrateCapellAdminPanelAction::run(new AdminPanelSetupOptionsData(panelPath: 'admin', createBackup: false));

    expect(changeStatuses($result)[$change])->toBe(AdminPanelChangeStatus::Manual)
        ->and(File::get($path))->toContain('// Ours');
})->with([
    'an entry of a list' => ["return \$panel->id('admin')->authMiddleware([\n    Authenticate::class,\n    // Ours: SetSitePermissionScope::class,\n    HostMiddleware::class,\n]);", 'site-permission-scope'],
    'a line above other steps' => ["// Ours: SetSitePermissionScope::class\n\$panel->id('admin');\n\nreturn \$panel;", 'site-permission-scope'],
    'a page' => ["return \$panel->id('admin')->pages([\n    // Ours: CapellDashboard::class,\n    HostPage::class,\n]);", 'dashboard'],
    'a widget' => ["return \$panel->id('admin')->widgets([\n    // Ours: ...CapellAdmin::getWidgets(),\n    HostWidget::class,\n]);", 'widgets'],
    'the navigation' => ["return \$panel->id('admin')\n    // Ours: ->navigationItems(CapellAdmin::getNavigationItems())->navigationGroups(CapellAdmin::getNavigationGroups())\n    ->navigationItems([]);", 'navigation'],
]);

it("reads a panel's settings without its comments when it lists the panels", function (string $body, bool $integrated): void {
    panelWithSettings($body);

    expect(DiscoverFilamentPanelsAction::run()->sole()->alreadyIntegrated)->toBe($integrated);
})->with([
    'in a comment' => ["return \$panel->id('admin'); // CapellAdminPlugin::make()", false],
    'for real' => ['return $panel->id(\'admin\')->plugin(\\' . CapellAdminPlugin::class . '::make());', true],
]);

function panelWithSettings(string $body): string
{
    $path = app_path('Providers/Filament/AdminPanelProvider.php');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<PHP
<?php

namespace App\\Providers\\Filament;

use Filament\\Http\\Middleware\\Authenticate;
use Filament\\Pages\\Dashboard;
use Filament\\Panel;
use Filament\\PanelProvider;
use Filament\\Widgets\\AccountWidget;

class AdminPanelProvider extends PanelProvider
{
    #[\\Override]
    public function panel(Panel \$panel): Panel
    {
        {$body}
    }
}
PHP);

    return $path;
}

/** @return array<string, AdminPanelChangeStatus> */
function changeStatuses(AdminPanelSetupResultData $result): array
{
    return array_column(array_map(static fn (AdminPanelChangeResultData $change): array => ['change' => $change->change, 'status' => $change->status], $result->changes), 'status', 'change');
}
