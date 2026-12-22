<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Unit\Filament\Plugin;

use Capell\Admin\Livewire\InfoBanner;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\AdminRouteProvenance;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Tests\AdminTestCase;
use Filament\Pages\Dashboard;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\RouteAction;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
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
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = realpath(sys_get_temp_dir()) . '/capell-volt-routes-' . bin2hex(random_bytes(6));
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
        foreach (['volt.page', 'volt.admin', 'volt.missing'] as $name) {
            $route = collect(Route::getRoutes()->getRoutes())->first(static fn (RoutingRoute $route): bool => $route->getName() === $name);
            $this->assertInstanceOf(RoutingRoute::class, $route);
            $route->prepareForSerialization();
            $route->setRouter(resolve(Router::class))->setContainer(app());
            $this->assertTrue(RouteAction::containsSerializedClosure($route->getAction()));
        }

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
