<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Unit\Filament\Plugin;

use Capell\Admin\Livewire\InfoBanner;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\AdminRouteProvenance;
use Capell\Admin\Support\ComposerPsr4Map;
use Capell\Admin\Support\Filament\FilamentPanels;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Tests\AdminTestCase;
use Closure;
use Filament\Pages\Dashboard;
use Generator;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\RouteAction;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Iterator;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Livewire\Volt\VoltServiceProvider;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use SplFileInfo;

/**
 * `Volt::route()` registers a closure of Volt's own, so a page is judged by the component it shows: the
 * application's pages are served, admin pages registered outside a panel are not, and neither is a page
 * whose component cannot be found.
 */
final class InstalledPanelRuntimeVoltRouteTest extends AdminTestCase
{
    private const string COUNTER = <<<'BLADE'
        <?php

        new class extends \Livewire\Component {
            public int $count = 1;

            public function increment(): void { $this->count++; }
        }; ?>

        <div>Counter {{ $count }}</div>
        BLADE;

    private string $directory;

    protected function setUp(): void
    {
        // The package directory is read as the application boots.
        $this->directory = realpath(sys_get_temp_dir()) . '/capell-volt-routes-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/package/src', 0755, true);
        parent::setUp();
        $views = [
            'layouts/volt' => '<html><body>{{ $slot }}</body></html>',
            'pages/class-based' => <<<'BLADE'
                <?php

                use Livewire\Volt\Component;

                new class extends Component { public string $label = 'class based'; }; ?>

                <div>Volt {{ $label }}</div>
                BLADE,
            'pages/anonymous' => <<<'BLADE'
                <?php

                use Livewire\Attributes\Title;
                use Livewire\Volt\Component;

                new #[Title('Anonymous')] class extends Component { public string $label = 'anonymous'; }; ?>

                <div>Volt {{ $label }}</div>
                BLADE,
            'pages/functional' => <<<'BLADE'
                <?php

                use function Livewire\Volt\state;

                state(['label' => 'functional']); ?>

                <div>Volt {{ $label }}</div>
                BLADE,
            'pages/settings/profile' => <<<'BLADE'
                <?php

                use function Livewire\Volt\state;

                state(['label' => auth()->user()->getAuthIdentifier()]); ?>

                <div>Volt profile {{ $label }}</div>
                BLADE,
            'pages/uses-an-object' => <<<'BLADE'
                <?php

                use function Livewire\Volt\state;

                $since = new DateTimeImmutable('2020-01-01');
                state(['label' => auth()->user()->getAuthIdentifier() . ' since ' . $since->format('Y')]); ?>

                <div>Volt profile {{ $label }}</div>
                BLADE,
            'pages/directory' => <<<'BLADE'
                <?php

                use function Livewire\Volt\{state, action};

                state(['count' => 1]);
                $increment = fn () => $this->count++; ?>

                <div>Volt directory {{ $count }}</div>
                BLADE,
            'pages/host-counter' => self::COUNTER,
            'package/resources/views/package-counter' => self::COUNTER,
            'package/resources/views/package-functional' => '<div>Package page</div>',
            'package/resources/views/queue' => '<div>Package page</div>',
            'pages/admin-page' => <<<'BLADE'
                <?php

                new class extends \Filament\Pages\Dashboard {}; ?>

                <div>Admin</div>
                BLADE,
        ];
        foreach ($views as $name => $contents) {
            File::ensureDirectoryExists(dirname($this->directory . '/' . $name));
            File::put($this->directory . '/' . $name . '.blade.php', $contents);
        }

        view()->addLocation($this->directory);
        config()->set('livewire.component_layout', 'layouts.volt');
        Volt::mount([$this->directory . '/pages']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    /** @return Iterator<string, array{string, string}> */
    public static function applicationPages(): Iterator
    {
        yield 'class-based' => ['class-based', 'Volt class based'];
        yield 'anonymous class with attributes' => ['anonymous', 'Volt anonymous'];
        yield 'functional' => ['functional', 'Volt functional'];
    }

    /** @return Iterator<string, array{bool}> */
    public static function routeStates(): Iterator
    {
        yield 'registered routes' => [false];
        yield 'cached routes' => [true];
    }

    /** @return Iterator<string, array{string}> */
    public static function refusedPages(): Iterator
    {
        yield 'a Filament page by class' => [Dashboard::class];
        yield 'a Capell admin component by class' => [InfoBanner::class];
        yield 'a single-file page built on a Filament page' => ['admin-page'];
        yield 'a view an admin package ships' => ['components.admin-package-page'];
        yield 'a component that does not exist' => ['missing.page'];
        yield 'an encoded fragment' => ['volt-anonymous-fragment-bWlzc2luZw=='];
    }

    #[DataProvider('applicationPages')]
    public function test_the_applications_volt_pages_are_served(string $component, string $text): void
    {
        Route::middleware('web')->group(static fn (): RoutingRoute => Volt::route('/volt-page', $component));

        $this->get('/volt-page')->assertOk()->assertSee($text);
        $this->assertSame([], $this->refused());
    }

    #[DataProvider('applicationPages')]
    public function test_the_applications_volt_pages_are_served_where_livewire_finds_them_first(string $component, string $text): void
    {
        Livewire::addLocation(viewPath: $this->directory . '/pages');
        Route::middleware('web')->group(static fn (): RoutingRoute => Volt::route('/volt-page', $component));

        $this->get('/volt-page')->assertOk()->assertSee($text);
    }

    /** A nested page in a nested group, whose own code needs the signed-in visitor, is judged without running it. */
    public function test_a_nested_volt_page_is_judged_without_running_its_code(): void
    {
        Route::middleware(['web'])->prefix('settings')->name('settings.')->group(static function (): void {
            Route::middleware('auth')->group(static fn (): RoutingRoute => Volt::route('profile', 'settings.profile')->name('profile'));
        });
        Route::get('/login', static fn (): string => 'login')->name('login');

        $this->assertSame([], $this->refused());
        $this->get('/settings/profile')->assertRedirect('/login');
        $user = $this->createUser();
        $this->actingAs($user)->get('/settings/profile')->assertOk()->assertSee('Volt profile ' . $user->getKey());
    }

    /** Creating an object does not make a page class-based, so its code still waits for the signed-in visitor. */
    public function test_a_functional_page_that_creates_an_object_is_judged_without_running_its_code(): void
    {
        Route::middleware(['web', 'auth'])->group(static fn (): RoutingRoute => Volt::route('/volt-object', 'uses-an-object'));
        Route::get('/login', static fn (): string => 'login')->name('login');

        $this->get('/volt-object')->assertRedirect('/login');
        $user = $this->createUser();
        $this->actingAs($user)->get('/volt-object')->assertOk()->assertSee('Volt profile ' . $user->getKey() . ' since 2020');
    }

    /** `directory` is also a class of PHP's own and `queue` a facade's alias; neither is the page. */
    #[DataProvider('routeStates')]
    public function test_a_page_named_like_a_class_is_judged_by_its_view(bool $cached): void
    {
        Volt::mount([$this->directory . '/pages', $this->directory . '/package/resources/views']);
        Route::middleware('web')->group(static function (): void {
            Volt::route('/volt-directory', 'directory')->name('volt.directory');
            Volt::route('/volt-queue', 'queue')->name('volt.queue');
        });
        if ($cached) {
            $this->cacheRoutes(['volt.directory', 'volt.queue']);
        }

        $payload = $this->payload($this->get('/volt-directory')->assertOk()->assertSee('Volt directory 1'));
        $this->update($payload)->assertOk()->assertJsonPath('components.0.effects.html', static fn (?string $html): bool => str_contains((string) $html, 'Volt directory 2'));

        $this->get('/volt-queue')->assertStatus(503);
        $this->actingAsUser()->get('/volt-queue')->assertStatus(503);
        $this->actingAsAdmin()->get('/volt-queue')->assertStatus(503);
    }

    /** A page is judged by the view it is written in, not by the file Livewire compiles it to. */
    #[DataProvider('routeStates')]
    public function test_a_packages_page_through_livewires_own_route_is_judged_by_its_view(bool $cached): void
    {
        Livewire::addLocation(viewPath: $this->directory . '/pages');
        Livewire::addLocation(viewPath: $this->directory . '/package/resources/views');
        Volt::mount([$this->directory . '/package/resources/views']);
        Route::middleware('web')->group(static function (): void {
            Route::livewire('/volt-host', 'host-counter')->name('volt.host');
            Route::livewire('/volt-package', 'package-counter')->name('volt.package');
            Route::livewire('/volt-functional', 'package-functional')->name('volt.functional');
        });
        if ($cached) {
            $this->cacheRoutes(['volt.host', 'volt.package', 'volt.functional']);
        }

        $payload = $this->payload($this->get('/volt-host')->assertOk()->assertSee('Counter 1'));
        $this->update($payload)->assertOk()->assertJsonPath('components.0.effects.html', static fn (?string $html): bool => str_contains((string) $html, 'Counter 2'));

        foreach (['/volt-package', '/volt-functional'] as $uri) {
            $this->get($uri)->assertStatus(503);
            $this->actingAsUser()->get($uri)->assertStatus(503);
            $this->actingAsAdmin()->get($uri)->assertStatus(503);
            auth()->logout();
        }
    }

    /** Volt pages in a panel's `routes()` group use the panel's sign-in unless they are declared for guests. */
    #[DataProvider('routeStates')]
    public function test_a_volt_page_in_the_panels_routes_group_uses_its_sign_in(bool $cached): void
    {
        $panel = FilamentPanels::get('admin');
        Route::prefix('admin')->name('filament.admin.')->middleware($panel->getMiddleware())->group(static function (): void {
            Volt::route('volt-members', 'directory')->name('volt-members');
            AdminRouteProvenance::panel('admin', static fn (): RoutingRoute => Volt::route('volt-welcome', 'directory')->name('volt-welcome'), guests: true);
        });
        if ($cached) {
            $this->cacheRoutes(['filament.admin.volt-members', 'filament.admin.volt-welcome']);
        }

        $welcome = $this->payload($this->get('/admin/volt-welcome')->assertOk()->assertSee('Volt directory 1'));
        $this->update($welcome)->assertOk();
        $this->get('/admin/volt-members')->assertRedirect('/admin/login');
        $this->actingAsUser()->get('/admin/volt-members')->assertForbidden();

        $members = $this->payload($this->actingAsAdmin()->get('/admin/volt-members')->assertOk()->assertSee('Volt directory 1'));
        $this->update($members)->assertOk();
        $this->actingAsUser();
        $this->update($members)->assertForbidden();
        auth()->logout();
        $this->update($members)->assertUnauthorized();
    }

    #[DataProvider('refusedPages')]
    public function test_admin_and_unknown_volt_pages_outside_a_panel_are_refused(string $component): void
    {
        // Livewire reads a single-file page built on any component; Volt alone would show it as a plain view.
        Livewire::addLocation(viewPath: $this->directory . '/pages');
        if ($component === 'components.admin-package-page') {
            $component = $this->mountAdminPackageView();
        }

        Route::middleware('web')->group(static fn (): RoutingRoute => Volt::route('/volt-admin', $component)->name('volt.admin'));
        AdminRouteProvenance::host(static fn (): RoutingRoute => Volt::route('/volt-declared', $component)->name('volt.declared'));

        $this->assertCount(2, $this->refused());
        $this->get('/volt-admin')->assertStatus(503);
        $this->actingAsAdmin()->get('/volt-admin')->assertStatus(503);
        $this->get('/volt-declared')->assertStatus(503);
    }

    /** A cached closure is never read, so the component's name travels beside it. */
    public function test_cached_volt_pages_are_still_judged_by_their_component(): void
    {
        Route::middleware('web')->group(static function (): void {
            Volt::route('/volt-page', 'functional')->name('volt.page');
            Volt::route('/volt-admin', Dashboard::class)->name('volt.admin');
            Volt::route('/volt-missing', 'missing.page')->name('volt.missing');
        });
        $this->cacheRoutes(['volt.page', 'volt.admin', 'volt.missing']);

        $this->get('/volt-page')->assertOk()->assertSee('Volt functional');
        $this->get('/volt-admin')->assertStatus(503);
        $this->get('/volt-missing')->assertStatus(503);
    }

    public function test_a_volt_page_on_the_admin_path_or_in_a_panel_keeps_that_panels_rules(): void
    {
        Route::middleware('web')->group(static fn (): RoutingRoute => Volt::route('/admin/volt-page', 'functional'));
        AdminRouteProvenance::panel(AdminPanelEntrypoint::PANEL, static function (): void {
            Route::middleware('web')->group(static fn (): RoutingRoute => Volt::route('/volt-panel', 'functional'));
        });

        $this->get('/admin/volt-page')->assertStatus(503);
        $this->get('/volt-panel')->assertRedirect('/admin/login');
        $this->actingAsUser()->get('/volt-panel')->assertForbidden();
        $this->actingAsAdmin()->get('/volt-panel')->assertOk()->assertSee('Volt functional');
    }

    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [...parent::getPackageProviders($app), VoltServiceProvider::class];
    }

    /** Composer's map as registered, with a package under the admin namespace added. */
    #[Override]
    protected function overrideApplicationBindings($app): array
    {
        $source = $this->directory . '/package/src';
        $app->instance(ComposerPsr4Map::class, new ComposerPsr4Map(static function () use ($source): Generator {
            yield from new ComposerPsr4Map()->prefixes();
            yield 'Capell\\Admin\\VoltPackageFixture\\' => [$source];
        }));

        return parent::overrideApplicationBindings($app);
    }

    /** @param list<string> $names */
    private function cacheRoutes(array $names): void
    {
        foreach ($names as $name) {
            $route = collect(Route::getRoutes()->getRoutes())->first(static fn (RoutingRoute $route): bool => $route->getName() === $name);
            $this->assertInstanceOf(RoutingRoute::class, $route);
            $closure = $route->getAction('uses') instanceof Closure;
            $route->prepareForSerialization();
            $route->setRouter(resolve(Router::class))->setContainer(app());
            $this->assertSame($closure, RouteAction::containsSerializedClosure($route->getAction()));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(TestResponse $response): array
    {
        preg_match('/wire:snapshot="([^"]+)"/', (string) $response->getContent(), $matches);
        $snapshot = $matches[1] ?? '';
        $this->assertNotSame('', $snapshot);

        return ['components' => [['snapshot' => html_entity_decode($snapshot, ENT_QUOTES), 'updates' => [], 'calls' => [['path' => '', 'method' => 'increment', 'params' => []]]]]];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function update(array $payload): TestResponse
    {
        Livewire::flushState();

        return $this->withHeader('X-Livewire', 'true')->postJson(Livewire::getUpdateUri(), $payload);
    }

    /** Any view without a class is a functional component to Volt, so one Capell already ships stands in for a page. */
    private function mountAdminPackageView(): string
    {
        $views = dirname(__DIR__, 4) . '/resources/views/components';
        Volt::mount([$views]);
        $file = collect(File::files($views))->first(static fn (SplFileInfo $file): bool => str_ends_with($file->getFilename(), '.blade.php'));
        $this->assertInstanceOf(\Symfony\Component\Finder\SplFileInfo::class, $file);

        return basename((string) $file->getFilename(), '.blade.php');
    }

    /** @return list<string> */
    private function refused(): array
    {
        return array_values(array_filter(resolve(InstalledPanelRuntime::class)->refusedRoutes(), static fn (string $route): bool => str_contains($route, 'volt') || str_contains($route, 'settings')));
    }
}
