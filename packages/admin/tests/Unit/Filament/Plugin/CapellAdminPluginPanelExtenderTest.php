<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Extenders\AdminPanelExtender;
use Capell\Admin\Contracts\Extenders\DeclaresFullPageOnlyMiddleware;
use Capell\Admin\Enums\SidebarCollapseEnum;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Http\Middleware\AddAdminSecurityHeaders;
use Capell\Admin\Http\Middleware\EnforceLockdownAdminAccess;
use Capell\Admin\Http\Middleware\SetSitePermissionScope;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\LatePanelRuntimeProvider;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\LateRuntimePage;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\LateRuntimeResource;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\LateRuntimeWidget;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\LateSecurityMiddleware;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\LateSecurityPanelExtender;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\LateTopologyRuntimeProvider;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\RuntimeAllowMiddleware;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\RuntimeBlockMiddleware;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\RuntimeCounterComponent;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\RuntimeFullPageOnlyMiddleware;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\RuntimeTenantMiddleware;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\RuntimeWireBlockMiddleware;
use Capell\Admin\Tests\Fixtures\Filament\Plugin\TestAdminPanelExtender;
use Capell\Core\Actions\DisablePackageAction;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\UninstallPackageAction;
use Capell\Core\Contracts\AdminPermissionSynchronizer;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Marketplace\Actions\PropagateMarketplaceRuntimeStateAction;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Capell\Tests\Support\StylesheetRuntime;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\IdentifyTenant;
use Filament\Http\Middleware\SetUpPanel;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Facades\FilamentView;
use Filament\Support\View\ViewManager;
use Filament\View\PanelsRenderHook;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Queue\QueueManager;
use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

use function Pest\Laravel\get;

use Symfony\Component\Process\Process;

beforeEach(function (): void {
    TestAdminPanelExtender::$called = false;
});

it('runs tagged admin panel extenders while registering the admin plugin', function (): void {
    app()->tag([TestAdminPanelExtender::class], AdminPanelExtender::TAG);

    CapellAdminPlugin::make()->register(Panel::make());

    expect(TestAdminPanelExtender::$called)->toBeTrue();
});

it('retains duplicate extender registrations while applying each tag entry once', function (): void {
    $extender = new class implements AdminPanelExtender
    {
        public int $calls = 0;

        #[Override]
        public function extend(Panel $panel): void
        {
            $this->calls++;
        }
    };
    app()->instance('runtime.counted-extender', $extender);
    app()->tag(['runtime.counted-extender', 'runtime.counted-extender'], AdminPanelExtender::TAG);

    $panel = Panel::make()->id('site-admin');
    resolve(InstalledPanelRuntime::class)->extend($panel);
    resolve(InstalledPanelRuntime::class)->extend($panel);

    expect($extender->calls)->toBe(2);
});

it('refuses only the existing route that late authentication middleware cannot identify', function (): void {
    $panel = Panel::make()->id('runtime-empty');
    $route = capell_runtime_panel_route('runtime-empty', static fn (): IlluminateRoute => Route::get('runtime-empty/probe', static fn (): string => 'probe')->middleware(Authenticate::class)->name('probe'));
    app()->tag([LateSecurityPanelExtender::class], AdminPanelExtender::TAG);

    resolve(InstalledPanelRuntime::class)->extend($panel);

    expect(resolve(InstalledPanelRuntime::class)->isRouteRefused($route))->toBeTrue()
        ->and(resolve(InstalledPanelRuntime::class)->isUnavailable('runtime-empty'))->toBeFalse();
    $this->get('/runtime-empty/probe')->assertStatus(503);
});

it('denies requests and refuses retry after an extender partially fails', function (): void {
    $panel = Panel::make()->id('runtime-retry')->authMiddleware([RuntimeAllowMiddleware::class]);
    capell_runtime_panel_route('runtime-retry', static fn (): IlluminateRoute => Route::get('runtime-retry/probe', static fn (): string => 'probe')
        ->middleware([RuntimeAllowMiddleware::class])->name('probe'));
    $extender = new class implements AdminPanelExtender
    {
        public bool $fail = true;

        #[Override]
        public function extend(Panel $panel): void
        {
            $panel->authMiddleware([LateSecurityMiddleware::class]);
            throw_if($this->fail, RuntimeException::class, 'Extender failed after changing the panel.');
        }
    };
    app()->instance('runtime.retry-extender', $extender);
    app()->tag(['runtime.retry-extender'], AdminPanelExtender::TAG);

    expect(fn () => resolve(InstalledPanelRuntime::class)->extend($panel))->toThrow(RuntimeException::class);
    $extender->fail = false;
    $this->get('/runtime-retry/probe')->assertStatus(503);
    expect(fn () => resolve(InstalledPanelRuntime::class)->extend($panel))->toThrow(RuntimeException::class, 'fresh application');
    expect(array_count_values($panel->getAuthMiddleware())[LateSecurityMiddleware::class])->toBe(1);
});

it('registers the site switcher before the topbar search and Tools after it', function (): void {
    $panel = Panel::make()->id('site-admin');

    CapellAdminPlugin::make()->register($panel);

    $views = capell_boot_panel_render_hooks($panel);
    $before = $views->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE)->toHtml();
    $after = $views->renderHook(PanelsRenderHook::GLOBAL_SEARCH_AFTER)->toHtml();

    expect($before)->toContain('data-capell-site-switcher')
        ->not->toContain('data-capell-header-actions')
        ->and($after)->toContain('data-capell-header-actions')
        ->not->toContain('data-capell-site-switcher');
});

it('starts a hidden-until-opened sidebar without the collapsed navigation rail', function (): void {
    $settings = resolve(AdminSettings::class);
    $settings->sidebar_collapsible = SidebarCollapseEnum::HiddenUntilOpened;
    $settings->save();

    app()->forgetInstance(AdminSettings::class);

    $panel = Panel::make()->id('site-admin');

    CapellAdminPlugin::make()->register($panel);

    expect($panel->isSidebarCollapsibleOnDesktop())->toBeFalse()
        ->and($panel->isSidebarFullyCollapsibleOnDesktop())->toBeTrue();

    $headStart = capell_boot_panel_render_hooks($panel)->renderHook(PanelsRenderHook::HEAD_START)->toHtml();

    expect($headStart)->toContain('capell.admin.navigation.opened');
    $process = new Process(['node', '-e', <<<'JS_WRAP'
    const vm = require('node:vm');
    const html = process.argv[1];
    const scripts = [...html.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)].map(match => match[1]);
    function run(opened, unavailable = false) {
        const local = new Map([['isOpen', 'true'], ['isOpenDesktop', 'true']]);
        const session = new Map(opened ? [['capell.admin.navigation.opened', 'true']] : []);
        const storage = values => ({
            getItem(key) { if (unavailable) throw Error('unavailable'); return values.get(key) ?? null; },
            setItem(key, value) { if (unavailable) throw Error('unavailable'); values.set(key, value); },
        });
        let click;
        class Element { closest(selector) { return selector === '.fi-topbar-open-sidebar-btn' ? this : null; } }
        const context = { window: { localStorage: storage(local), sessionStorage: storage(session) },
            document: { addEventListener(event, handler) { if (event === 'click') click = handler; } }, Element };
        scripts.forEach(script => vm.runInNewContext(script, context));
        const initial = Object.fromEntries(local);
        click({ target: new Element });
        return { initial, opened: session.get('capell.admin.navigation.opened') ?? null };
    }
    console.log(JSON.stringify([run(false), run(true), run(false, true)]));
    JS_WRAP, $headStart]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        ['initial' => ['isOpen' => 'false', 'isOpenDesktop' => 'false'], 'opened' => 'true'],
        ['initial' => ['isOpen' => 'true', 'isOpenDesktop' => 'true'], 'opened' => 'true'],
        ['initial' => ['isOpen' => 'true', 'isOpenDesktop' => 'true'], 'opened' => null],
    ]);
});

it("links Capell's own stylesheets on every page of its panel, before the panel's theme", function (): void {
    $html = (string) get('/admin/login')->assertOk()->getContent();

    foreach (['capell-admin.css', 'capell-panel.css'] as $stylesheet) {
        expect(substr_count($html, '/css/capell-app/admin/' . $stylesheet))->toBe(1);
    }

    // Admin settings and the host's theme can still restyle what these files set.
    expect(strpos($html, 'admin-layer-order.css'))->toBeLessThan((int) strpos($html, 'capell-admin.css'));
});

it('ships stylesheets a browser can read without a build', function (string $stylesheet): void {
    $css = File::get(dirname(__DIR__, 4) . '/resources/css/' . $stylesheet);

    expect($css)->not->toContain('@apply')
        ->not->toContain('@reference')
        ->not->toContain('@import');
})->with(['capell-admin.css', 'capell-panel.css']);

it('shows with an outline which menu link, tab, row link or button the keyboard is on', function (string $control): void {
    $css = (string) preg_replace('~/\*.*?\*/~s', '', File::get(dirname(__DIR__, 4) . '/resources/css/capell-panel.css'));
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

    $outlines = array_filter($rules, static fn (array $rule): bool => in_array($control . ':focus-visible', array_map(trim(...), explode(',', $rule[1])), true)
        && preg_match('/outline:\s*2px solid/', $rule[2]) === 1);

    expect($outlines)->toHaveCount(1);
})->with(['.fi-sidebar-item-btn', '.fi-tabs-item', '.fi-ta-cell a', '.fi-btn']);

it("keeps rules for Filament's own elements out of the stylesheet an application's panel also loads", function (): void {
    $css = (string) preg_replace('~/\*.*?\*/~s', '', File::get(dirname(__DIR__, 4) . '/resources/css/capell-admin.css'));
    preg_match_all('/([^{}]+)\{/', $css, $rules);
    $selectors = array_filter(
        array_map(trim(...), explode(',', implode(',', $rules[1]))),
        static fn (string $selector): bool => $selector !== '' && ! str_starts_with($selector, '@'),
    );

    expect($selectors)->not->toBeEmpty()->each->toMatch('/^(\.dark\s+)?\.capell-/');
});

it('registers the shared Tailwind layer order as a request-loaded Filament asset', function (): void {
    $styles = FilamentAsset::getStyles([AdminServiceProvider::$packageName]);

    expect($styles)->toHaveCount(3)
        ->and($styles[0])->toBeInstanceOf(Css::class)
        ->and($styles[0]->getId())->toBe(AdminServiceProvider::CSS_LAYER_ORDER_ASSET_ID)
        ->and($styles[0]->isLoadedOnRequest())->toBeTrue()
        ->and($styles[0]->getPath())->toBeFile();
});

it('keeps the shared Tailwind layer declaration in cascade order', function (): void {
    $styles = FilamentAsset::getStyles([AdminServiceProvider::$packageName]);
    $path = $styles[0]->getPath();

    expect($path)->toBeString();
    assert(is_string($path));

    $result = StylesheetRuntime::inspect($path);
    expect($result['layers'])->toBe(['properties', 'theme', 'base', 'components', 'utilities']);
});

it('loads the shared Tailwind layer order through the Filament styles hook', function (): void {
    $panel = Panel::make()->id('site-admin');

    CapellAdminPlugin::make()->register($panel);

    $stylesBefore = capell_boot_panel_render_hooks($panel)->renderHook(PanelsRenderHook::STYLES_BEFORE)->toHtml();

    expect(substr_count($stylesBefore, '/css/capell-app/admin/admin-layer-order.css'))->toBe(1)
        ->and($stylesBefore)->toContain('rel="stylesheet"');
});

it('keeps the layer prelude on the uninstalled admin path', function (): void {
    CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName, false);

    $panel = Panel::make()->id('site-admin');

    CapellAdminPlugin::make()->register($panel);

    $renderedHooks = capell_boot_panel_render_hooks($panel)->renderHook(PanelsRenderHook::STYLES_BEFORE)->toHtml();

    expect($renderedHooks)
        ->toContain('rel="stylesheet"')
        ->toContain('/css/capell-app/admin/admin-layer-order.css');
});

it('emits the layer-order stylesheet before a registered extension stylesheet', function (): void {
    FilamentAsset::register([
        Css::make('layered-extension-fixture', 'https://example.test/layered-extension.css'),
    ], 'layered-extension-fixture');

    $html = get('/admin/login')->assertOk()->getContent();
    $preludePosition = strpos($html, 'admin-layer-order.css');
    $extensionPosition = strpos($html, 'https://example.test/layered-extension.css');

    expect(substr_count($html, 'admin-layer-order.css'))->toBe(1);
    expect($preludePosition)->toBeInt();
    expect($extensionPosition)->toBeInt();
    assert(is_int($preludePosition));
    assert(is_int($extensionPosition));

    expect($preludePosition)->toBeLessThan($extensionPosition);
});

it('holds an existing authenticated route to the host stack and the late extender middleware', function (): void {
    $panel = FilamentPanels::get('admin');
    $route = capell_runtime_panel_route('admin', static fn (): IlluminateRoute => Route::get('/admin/runtime-delta-probe', static fn (): string => 'ok')
        ->middleware([Authenticate::class])
        ->name('runtime-delta-probe'));
    app()->tag([LateSecurityPanelExtender::class], AdminPanelExtender::TAG);

    resolve(InstalledPanelRuntime::class)->extend($panel);

    // Every panel route carries the host's own authentication stack and the package contribution.
    expect($panel->getAuthMiddleware())->toContain(EnforceLockdownAdminAccess::class)
        ->and($route->gatherMiddleware())->toContain(LateSecurityMiddleware::class)
        ->toContain(EnforceLockdownAdminAccess::class)
        ->toContain(SetSitePermissionScope::class);
});

it('captures the provider-built panel baseline after the provider registers its own middleware', function (): void {
    app()->instance(InstalledPanelRuntime::class, new InstalledPanelRuntime(resolve(Router::class)));
    $panel = new AdminPanelProvider(app())->panel(Panel::make());
    $route = capell_runtime_panel_route('admin', static fn (): IlluminateRoute => Route::get('/admin/provider-baseline-probe', static fn (): string => 'ok')
        ->middleware([Authenticate::class])
        ->name('provider-baseline-probe'));

    resolve(InstalledPanelRuntime::class)->extend($panel);

    // Provider-owned middleware is the host stack every panel route carries, never a package contribution.
    expect($route->gatherMiddleware())->toContain(Authenticate::class)
        ->toContain(SetSitePermissionScope::class)
        ->toContain(EnforceLockdownAdminAccess::class)
        ->toContain(AddAdminSecurityHeaders::class)
        ->toContain(EncryptCookies::class)
        ->not->toContain(LateSecurityMiddleware::class);

    app()->tag([LateSecurityPanelExtender::class], AdminPanelExtender::TAG);
    resolve(InstalledPanelRuntime::class)->extend($panel);
    $route->computedMiddleware = null;

    // Only the extender's addition is new; the host stack is not duplicated.
    $pipeline = $route->gatherMiddleware();
    expect($pipeline)->toContain(LateSecurityMiddleware::class)
        ->and(array_count_values(array_filter($pipeline, is_string(...)))[SetSitePermissionScope::class] ?? 0)->toBe(1)
        ->and(array_count_values(array_filter($pipeline, is_string(...)))[EncryptCookies::class] ?? 0)->toBe(1);
});

it('executes provider-owned lockdown through a real authenticated callback while only the extender middleware forms the delta', function (): void {
    config()->set('capell.lockdown.file', storage_path('framework/testing/panel-baseline-lockdown.json'));
    File::delete(config('capell.lockdown.file'));
    app()->instance(InstalledPanelRuntime::class, new InstalledPanelRuntime(resolve(Router::class)));
    $panel = new AdminPanelProvider(app())->panel(Panel::make());
    $route = capell_runtime_panel_route('admin', static fn (): IlluminateRoute => Route::get('/admin/provider-baseline-callback', static fn (): string => 'callback-ran')
        ->middleware($panel->getMiddleware())
        ->middleware($panel->getAuthMiddleware())
        ->name('provider-baseline-callback'));
    Filament::setCurrentPanel(FilamentPanels::get('admin'));
    $this->actingAsAdmin();
    $this->get('/admin/provider-baseline-callback')->assertOk()->assertSee('callback-ran');

    resolve(LockdownStore::class)->activateFor($this->createUserWithRole('super_admin'));
    $this->get('/admin/provider-baseline-callback')->assertStatus(423)->assertDontSee('callback-ran');

    $before = $route->gatherMiddleware();
    resolve(InstalledPanelRuntime::class)->extend($panel);
    app()->tag([LateSecurityPanelExtender::class], AdminPanelExtender::TAG);
    resolve(InstalledPanelRuntime::class)->extend($panel);
    $route->computedMiddleware = null;
    $delta = array_values(array_diff($route->gatherMiddleware(), $before));

    expect($before)->toContain(EnforceLockdownAdminAccess::class)
        ->and($delta)->toBe([LateSecurityMiddleware::class]);
    File::delete(config('capell.lockdown.file'));
});

it('applies a late security extender to an existing panel and its existing authenticated routes', function (bool $compiled): void {
    $panel = FilamentPanels::get('admin');
    Filament::setCurrentPanel($panel);
    $this->actingAsAdmin();
    // The route has already copied the panel middleware before installation.
    capell_runtime_panel_route('admin', static fn (): IlluminateRoute => Route::get('/admin/runtime-security-probe', fn (): string => 'protected')
        ->middleware($panel->getMiddleware())
        ->middleware($panel->getAuthMiddleware())
        ->name('runtime-security-probe'));
    if ($compiled) {
        $routes = resolve(Router::class)->getRoutes();
        throw_unless($routes instanceof RouteCollection, RuntimeException::class, 'Expected uncached fixture routes.');

        resolve(Router::class)->setCompiledRoutes($routes->compile());
    }

    $this->get('/admin/runtime-security-probe')->assertOk();
    CapellCore::registerPackage('test/panel-runtime');
    CapellCore::forcePackageInstalled('test/panel-runtime', false);
    app()->register(LatePanelRuntimeProvider::class);
    InstallPackageAction::run(CapellCore::getPackage('test/panel-runtime'));
    $this->get('/admin/runtime-security-probe')->assertRedirect('/admin/change-password');
    CapellAdminPlugin::make()->synchronizeCurrentPanelAdminSurface();
    CapellAdminPlugin::make()->synchronizeCurrentPanelAdminSurface();
    $this->get('/admin/runtime-security-probe')->assertRedirect('/admin/change-password');
    expect(array_count_values($panel->getAuthMiddleware())[LateSecurityMiddleware::class] ?? 0)->toBe(1);
})->with([false, true]);

it('defers new pages resources and widgets until a fresh application constructs routes', function (): void {
    $panel = FilamentPanels::get('admin');
    CapellCore::registerPackage('test/panel-runtime');
    CapellCore::forcePackageInstalled('test/panel-runtime', false);
    app()->register(LatePanelRuntimeProvider::class);
    InstallPackageAction::run(CapellCore::getPackage('test/panel-runtime'));
    CapellAdminPlugin::make()->synchronizePanelAdminSurface($panel);
    expect($panel->getPages())->not->toContain(LateRuntimePage::class)
        ->and($panel->getResources())->not->toContain(LateRuntimeResource::class)
        ->and($panel->getWidgets())->not->toContain(LateRuntimeWidget::class);
    $this->get('/admin/late-runtime')->assertNotFound();
});

it('completes an install whose panel extender changes topology after boot and defers the panel to a fresh application', function (): void {
    $panel = FilamentPanels::get('admin');
    CapellCore::registerPackage('test/panel-topology');
    CapellCore::forcePackageInstalled('test/panel-topology', false);
    app()->register(LateTopologyRuntimeProvider::class);

    InstallPackageAction::run(CapellCore::getPackage('test/panel-topology'));

    expect(CapellExtension::query()->where('composer_name', 'test/panel-topology')->first()?->status)->toBe(ExtensionStatusEnum::Enabled)
        ->and(CapellCore::isPackageEnabled('test/panel-topology'))->toBeTrue()
        ->and(resolve(InstalledRuntimeLifecycle::class)->packageFailed('test/panel-topology'))->toBeFalse()
        ->and(resolve(InstalledRuntimeLifecycle::class)->isUnavailable())->toBeFalse()
        // The process that saw the late topology must not serve the half-built panel.
        ->and(resolve(InstalledPanelRuntime::class)->isUnavailable('admin'))->toBeTrue()
        ->and(resolve(InstalledPanelRuntime::class)->requiresFreshApplication('admin'))->toBeTrue()
        // Install-time permission sync must therefore boot a fresh application.
        ->and(resolve(AdminPermissionSynchronizer::class)->hasBootedPanel())->toBeFalse();
    $this->get('/admin/login')->assertStatus(503);
    expect(fn () => resolve(InstalledPanelRuntime::class)->extend($panel))->toThrow(RuntimeException::class, 'fresh application');

    // Later installs in the same run continue against the deferred panel.
    CapellCore::registerPackage('test/after-topology');
    InstallPackageAction::run(CapellCore::getPackage('test/after-topology'));
    expect(CapellCore::isPackageEnabled('test/after-topology'))->toBeTrue();
});

it('closes existing routes after ambiguous security refresh', function (): void {
    $panel = Panel::make()->id('runtime-ambiguous');
    capell_runtime_panel_route('runtime-ambiguous', static fn (): IlluminateRoute => Route::get('/runtime-ambiguous/probe', static fn (): string => 'open')->middleware(Authenticate::class)->name('probe'));
    app()->tag([LateSecurityPanelExtender::class], AdminPanelExtender::TAG);
    resolve(InstalledPanelRuntime::class)->extend($panel);
    $this->get('/runtime-ambiguous/probe')->assertStatus(503);
});

it('protects grouped unnamed and tenant routes during late security refresh', function (string $shape): void {
    $panel = Panel::make()->id('coverage')->authMiddleware([RuntimeAllowMiddleware::class]);
    Filament::registerPanel($panel);
    resolve(Router::class)->middlewareGroup('runtime-auth', [RuntimeAllowMiddleware::class]);
    resolve(Router::class)->middlewareGroup('runtime-panel', ['panel:coverage', RuntimeAllowMiddleware::class]);

    $middleware = match ($shape) {
        'group' => ['runtime-auth'],
        'unnamed' => ['panel:coverage', RuntimeAllowMiddleware::class],
        'unnamed-excluded-setup' => ['runtime-panel'],
        'tenant' => [RuntimeAllowMiddleware::class, IdentifyTenant::class],
        default => throw new LogicException('Unknown route fixture.'),
    };
    // Registered in a group running the panel's middleware, or named for the panel, as the panel's own routes are.
    $route = null;
    Route::group([...(str_starts_with($shape, 'unnamed') ? [] : ['as' => 'filament.coverage.']), 'middleware' => $middleware], static function () use (&$route): void {
        $route = Route::get('/runtime-coverage', static fn (): string => 'open')->name('probe');
    });
    throw_unless($route instanceof IlluminateRoute, RuntimeException::class, 'Expected the coverage route.');
    if ($shape === 'unnamed-excluded-setup') {
        $route->withoutMiddleware(SetUpPanel::class . ':coverage');
    }

    $extender = new class implements AdminPanelExtender
    {
        #[Override]
        public function extend(Panel $panel): void
        {
            $panel->authMiddleware([RuntimeBlockMiddleware::class]);
            $panel->tenantMiddleware([RuntimeTenantMiddleware::class]);
        }
    };
    app()->instance('runtime.coverage', $extender);
    app()->tag(['runtime.coverage'], AdminPanelExtender::TAG);

    resolve(InstalledPanelRuntime::class)->extend($panel);
    expect($route->middleware())->toContain(RuntimeBlockMiddleware::class);
    if ($shape === 'tenant') {
        expect($route->middleware())->toContain(RuntimeTenantMiddleware::class);
    }

    if ($shape === 'unnamed-excluded-setup') {
        // A route that excludes the panel's own setup cannot run the panel stack, so it is refused.
        $this->get('/runtime-coverage')->assertStatus(503);

        return;
    }

    $this->get('/runtime-coverage')->assertForbidden();
})->with(['group', 'unnamed', 'unnamed-excluded-setup', 'tenant']);

it('enforces default extender middleware on an existing Livewire update snapshot', function (): void {
    $panel = Panel::make()->id('runtime-wire')->authMiddleware([RuntimeAllowMiddleware::class], isPersistent: true);
    // A route a panel registered is served by that panel, which must be installed.
    resolve(PanelRegistry::class)->register($panel);
    Livewire::component('runtime.counter', RuntimeCounterComponent::class);
    capell_runtime_panel_route('runtime-wire', static fn (): IlluminateRoute => Route::get('/runtime-wire', static fn (): string => Livewire::mount('runtime.counter'))
        ->middleware([RuntimeAllowMiddleware::class])->name('counter'));
    $html = $this->get('/runtime-wire')->assertOk()->getContent();
    throw_unless(is_string($html), RuntimeException::class, 'Expected component HTML.');
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);
    $snapshot = html_entity_decode($matches[1] ?? throw new RuntimeException('Missing Livewire snapshot.'), ENT_QUOTES);
    $payload = ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => 'increment', 'params' => []]]]]];
    $uri = resolve(HandleRequests::class)->getUpdateUri();
    $this->postJson($uri, $payload, ['X-Livewire' => 'true'])->assertOk();
    $extender = new class implements AdminPanelExtender
    {
        #[Override]
        public function extend(Panel $panel): void
        {
            $panel->authMiddleware([RuntimeWireBlockMiddleware::class]);
        }
    };
    app()->instance('runtime.wire', $extender);
    app()->tag(['runtime.wire'], AdminPanelExtender::TAG);

    resolve(InstalledPanelRuntime::class)->extend($panel);
    $panel->register();
    $this->get('/runtime-wire')->assertForbidden();
    Livewire::flushState();
    $this->postJson($uri, $payload, ['X-Livewire' => 'true'])->assertForbidden();
});

it('denies excluded panel authentication instead of classifying the route as public', function (): void {
    $panel = Panel::make()->id('coverage')->path('runtime-coverage')->authMiddleware([RuntimeAllowMiddleware::class]);
    $route = Route::get('/runtime-coverage/probe', static fn (): string => 'open');
    $route->middleware([RuntimeAllowMiddleware::class])->withoutMiddleware([RuntimeAllowMiddleware::class])->name('filament.coverage.probe');
    $covered = capell_runtime_panel_route('coverage', static fn (): IlluminateRoute => Route::get('/runtime-coverage/covered', static fn (): string => 'covered')
        ->middleware([RuntimeAllowMiddleware::class])->name('covered'));
    app()->tag([LateSecurityPanelExtender::class], AdminPanelExtender::TAG);
    resolve(InstalledPanelRuntime::class)->extend($panel);
    $this->get('/runtime-coverage/probe')->assertStatus(503);
    expect(resolve(InstalledPanelRuntime::class)->isRouteRefused($route))->toBeTrue()
        ->and(resolve(InstalledPanelRuntime::class)->isRouteRefused($covered))->toBeFalse()
        ->and(resolve(InstalledPanelRuntime::class)->isUnavailable('coverage'))->toBeFalse();
});

it('denies Livewire updates after a partial runtime failure even if its route was not synchronised', function (string $failure): void {
    $panel = Panel::make()->id('failed-wire');
    // A route a panel registered is served by that panel, which must be installed.
    resolve(PanelRegistry::class)->register($panel);
    Livewire::component('runtime.failed-counter', RuntimeCounterComponent::class);
    capell_runtime_panel_route('failed-wire', static fn (): IlluminateRoute => Route::get('/runtime-failed-wire', static fn (): string => Livewire::mount('runtime.failed-counter'))->name('counter'));
    $html = $this->get('/runtime-failed-wire')->assertOk()->getContent();
    throw_unless(is_string($html), RuntimeException::class, 'Expected component HTML.');
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);
    $snapshot = html_entity_decode($matches[1] ?? throw new RuntimeException('Missing Livewire snapshot.'), ENT_QUOTES);
    $payload = ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => 'increment', 'params' => []]]]]];
    $uri = resolve(HandleRequests::class)->getUpdateUri();
    $this->postJson($uri, $payload, ['X-Livewire' => 'true'])->assertOk();
    $extender = new class implements AdminPanelExtender
    {
        #[Override]
        public function extend(Panel $panel): void
        {
            $panel->authMiddleware([RuntimeWireBlockMiddleware::class]);
            throw new RuntimeException('incomplete');
        }
    };
    app()->instance('runtime.failed-wire', $extender);
    app()->tag(['runtime.failed-wire'], AdminPanelExtender::TAG);

    if ($failure === 'hook') {
        CapellCore::registerPackage('test/wire-hook-failure');
        CapellCore::markPackageInstalled('test/wire-hook-failure');
        $runtime = resolve(InstalledRuntimeLifecycle::class);
        $runtime->register(LatePanelRuntimeProvider::class, 'test/wire-hook-failure', 'runtime', static function (): void {
            throw new RuntimeException('incomplete hook');
        });
        expect(fn () => $runtime->refresh())->toThrow(RuntimeException::class);
    } else {
        expect(fn () => resolve(InstalledPanelRuntime::class)->extend($panel))->toThrow(RuntimeException::class);
    }

    Livewire::flushState();
    $this->postJson($uri, $payload, ['X-Livewire' => 'true'])->assertStatus(503);
})->with(['hook', 'panel']);

it('denies the current response when an install caller catches a partial panel failure', function (): void {
    $panel = Panel::make()->id('caught-failure');
    $extender = new class implements AdminPanelExtender
    {
        #[Override]
        public function extend(Panel $panel): void
        {
            throw new RuntimeException('incomplete security');
        }
    };
    app()->instance('runtime.caught-failure', $extender);
    app()->tag(['runtime.caught-failure'], AdminPanelExtender::TAG);
    capell_runtime_panel_route('caught-failure', static fn (): IlluminateRoute => Route::get('/runtime-caught-failure', static function () use ($panel): string {
        try {
            resolve(InstalledPanelRuntime::class)->extend($panel);
        } catch (RuntimeException) {
            return 'caught but unsafe';
        }

        return 'ready';
    })->name('install'));
    $this->get('/runtime-caught-failure')->assertStatus(503);
});

it('round three confines failures to admin while unrelated entry points run', function (string $failure): void {
    $panel = FilamentPanels::get('admin');
    Route::get('/runtime-public', static fn (): string => 'public');
    $builder = new ApplicationBuilder(app());
    $builder->withRouting(health: '/up');

    try {
        app()->register(RouteServiceProvider::class, force: true);
    } finally {
        RouteServiceProvider::loadRoutesUsing(null);
    }

    if ($failure === 'hook') {
        CapellCore::registerPackage('test/failed-runtime');
        CapellCore::markPackageInstalled('test/failed-runtime');
        $runtime = resolve(InstalledRuntimeLifecycle::class);
        $runtime->register(LatePanelRuntimeProvider::class, 'test/failed-runtime', 'runtime', static function (): void {
            throw new RuntimeException('hook failure');
        });
        expect(fn () => $runtime->refresh())->toThrow(RuntimeException::class);
    } else {
        $extender = new class implements AdminPanelExtender
        {
            #[Override]
            public function extend(Panel $panel): void
            {
                throw new RuntimeException('panel failure');
            }
        };
        app()->instance('runtime.failure-scope', $extender);
        app()->tag(['runtime.failure-scope'], AdminPanelExtender::TAG);
        expect(fn () => resolve(InstalledPanelRuntime::class)->extend($panel))->toThrow(RuntimeException::class);
    }

    $this->get('/runtime-public')->assertOk();
    $this->get('/up')->assertOk();
    expect(Artisan::call('list'))->toBe(0);
    resolve(QueueManager::class)->connection('sync')->push(static function (): void {
        app()->instance('runtime.job-ran', true);
    });
    expect(resolve('runtime.job-ran'))->toBeTrue();
    $scheduled = false;
    $event = resolve(Schedule::class)->call(static function () use (&$scheduled): void {
        $scheduled = true;
    });
    $event->run(app());

    expect($scheduled)->toBeTrue();
    $this->get('/admin/login')->assertStatus(503);
    $inherited = clone app();
    expect($inherited->make(InstalledRuntimeLifecycle::class)->isUnavailable()
        || $inherited->make(InstalledPanelRuntime::class)->isUnavailable('admin'))->toBeTrue();
    $this->refreshApplication();
    capell_runtime_panel_route('admin', static fn (): IlluminateRoute => Route::get('/admin/runtime-recovered', static fn (): string => 'recovered')->middleware(Authenticate::class)->name('recovered'));
    // A fresh application serves the panel again instead of refusing it; its routes still require sign-in.
    $this->get('/admin/runtime-recovered')->assertRedirect('/admin/login');
})->with(['hook', 'panel']);

it('round three permits inherited panel synchronisation after deactivation', function (string $operation): void {
    $panel = FilamentPanels::get('admin');
    CapellCore::registerPackage('test/removed-runtime');
    CapellCore::markPackageInstalled('test/removed-runtime');
    CapellAdminPlugin::make()->synchronizePanelAdminSurface($panel);
    $owner = app();
    Container::setInstance(clone $owner);
    try {
        $package = CapellCore::getPackage('test/removed-runtime');
        if ($operation === 'uninstall') {
            UninstallPackageAction::run($package);
        } else {
            DisablePackageAction::run($package);
        }

        CapellAdminPlugin::make()->synchronizePanelAdminSurface($panel);
        expect(CapellCore::isPackageEnabled($package->name))->toBeFalse();
    } finally {
        Container::setInstance($owner);
    }
})->with(['disable', 'uninstall']);

it('round three honours an explicit full page only declaration during Livewire replay', function (): void {
    $panel = Panel::make()->id('full-page');
    // A route a panel registered is served by that panel, which must be installed.
    resolve(PanelRegistry::class)->register($panel);
    Livewire::component('runtime.full-page-counter', RuntimeCounterComponent::class);
    capell_runtime_panel_route('full-page', static fn (): IlluminateRoute => Route::get('/runtime-full-page', static fn (): string => Livewire::mount('runtime.full-page-counter'))->name('counter'));
    $html = $this->get('/runtime-full-page')->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', (string) $html, $matches);
    $snapshot = html_entity_decode($matches[1] ?? throw new RuntimeException('Missing Livewire snapshot.'), ENT_QUOTES);
    $payload = ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => [['path' => '', 'method' => 'increment', 'params' => []]]]]];
    $extender = new class implements AdminPanelExtender, DeclaresFullPageOnlyMiddleware
    {
        #[Override]
        public function extend(Panel $panel): void
        {
            $panel->middleware([RuntimeFullPageOnlyMiddleware::class], isPersistent: false);
        }

        #[Override]
        public function fullPageOnlyMiddleware(): array
        {
            return [RuntimeFullPageOnlyMiddleware::class];
        }
    };
    app()->instance('runtime.full-page', $extender);
    app()->tag(['runtime.full-page'], AdminPanelExtender::TAG);

    resolve(InstalledPanelRuntime::class)->extend($panel);
    $this->get('/runtime-full-page')->assertForbidden();
    Livewire::flushState();
    $this->postJson(resolve(HandleRequests::class)->getUpdateUri(), $payload, ['X-Livewire' => 'true'])->assertOk();
});

it('keeps an unrelated panel available after a panel-only refresh fails', function (): void {
    $panel = Panel::make()->id('one-panel');
    resolve(PanelRegistry::class)->register(Panel::make()->id('other-panel'));
    capell_runtime_panel_route('other-panel', static fn (): IlluminateRoute => Route::get('/runtime-other-panel', static fn (): string => 'other')->name('probe'));
    $extender = new class implements AdminPanelExtender
    {
        #[Override]
        public function extend(Panel $panel): void
        {
            throw new RuntimeException('one panel only');
        }
    };
    app()->instance('runtime.one-panel', $extender);
    app()->tag(['runtime.one-panel'], AdminPanelExtender::TAG);

    expect(fn () => resolve(InstalledPanelRuntime::class)->extend($panel))->toThrow(RuntimeException::class);
    $this->get('/runtime-other-panel')->assertOk();
});

it('reconciles a real compiled cache for a non-interactive Marketplace installation', function (): void {
    $panel = FilamentPanels::get('admin');
    CapellCore::registerPackage('test/panel-runtime');
    CapellCore::forcePackageInstalled('test/panel-runtime', false);
    app()->register(LatePanelRuntimeProvider::class);
    $path = app()->getCachedRoutesPath();
    $routes = resolve(Router::class)->getRoutes();
    throw_unless($routes instanceof RouteCollection, RuntimeException::class, 'Expected uncached fixture routes.');
    file_put_contents($path, '<?php return ' . var_export($routes->compile(), true) . ';');
    $panel->cacheComponents();
    try {
        InstallPackageAction::run(CapellCore::getPackage('test/panel-runtime'));
        config(['capell.multi_node' => false, 'octane.server' => null]);
        $attempt = MarketplaceInstallAttempt::query()->create([
            'composer_name' => 'test/panel-runtime',
            'extension_slug' => 'panel-runtime',
            'extension_name' => 'Panel Runtime',
            'kind' => 'plugin',
            'status' => 'succeeded',
            'context' => ['runtime_propagation' => 'pending'],
        ]);
        $notice = PropagateMarketplaceRuntimeStateAction::run($attempt);
        expect($attempt->refresh()->context['runtime_propagation'] ?? null)->toBe('ready');
        expect($notice)->toBeNull()->and(file_exists($path))->toBeFalse()
            ->and(file_exists($panel->getComponentCachePath()))->toBeFalse();
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }

        $panel->clearCachedComponents();
    }
});

it('does not query site or permission tables from palette hooks before installation', function (): void {
    $this->actingAsUser();
    Filament::setCurrentPanel(FilamentPanels::get('admin'));
    $panel = Panel::make()->id('site-admin');
    CapellAdminPlugin::make()->register($panel);
    CapellCore::markPackageUninstalled(AdminServiceProvider::$packageName);
    $views = capell_boot_panel_render_hooks($panel);
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $bodyStart = $views->renderHook(PanelsRenderHook::BODY_START)->toHtml();

        expect($bodyStart)->not->toContain('global-command-palette');

        $queries = collect(DB::getQueryLog())->pluck('query')->implode('\n');
        expect($queries)->not->toMatch('/\b(?:from|join)\s+["`\[]?(sites|roles|permissions|model_has_roles|model_has_permissions|role_has_permissions)\b/');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

/**
 * Boot the panel into a fresh Filament view manager and return it, so a test renders exactly the hooks
 * this panel registered through Filament's public render hook API.
 */
function capell_boot_panel_render_hooks(Panel $panel): ViewManager
{
    $views = new ViewManager;
    app()->instance(ViewManager::class, $views);
    FilamentView::clearResolvedInstances();

    $panel->boot();

    return $views;
}

/**
 * Register a route in the panel's route group, as Filament registers the panel's own routes, so the route
 * records that panel as its owner when it is added to the router.
 *
 * @param  Closure(): IlluminateRoute  $register
 */
function capell_runtime_panel_route(string $panel, Closure $register): IlluminateRoute
{
    $route = null;
    Route::name('filament.' . $panel . '.')->group(static function () use ($register, &$route): void {
        $route = $register();
    });
    Route::getRoutes()->refreshNameLookups();
    throw_unless($route instanceof IlluminateRoute, RuntimeException::class, 'Expected the panel route.');

    return $route;
}
