<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\RunInstallAction;
use Capell\Core\Enums\PackageScopeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\WelcomeRouteInstaller;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Feature\Commands\Fixtures\FakeMigrationFilesystem;
use Capell\Core\Tests\Feature\Commands\Fixtures\FakeRunInstallAction;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;

const STOCK_LARAVEL_ROUTES = <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});
PHP;

const APPLICATION_HOME_ROUTES = <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => 'ok');

Route::get('/', fn () => 'Our own front page');
PHP;

/** What Laravel's Livewire starter kit ships: a named welcome route, and a second file of routes. */
const STARTER_KIT_ROUTES = <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

require __DIR__.'/settings.php';
PHP;

/**
 * Installs into an application with the given routes/web.php, then asks for `/` as a visitor does.
 * Package steps are replaced by the pages they leave behind; the route step and the summary are the real ones.
 */
beforeEach(function (): void {
    config([
        'app.name' => 'Laravel',
        'capell-frontend.html_cache' => false,
        'capell-frontend.write_html_cache' => false,
    ]);
    Cache::flush();
    Storage::fake();

    $this->workspace = new OwnedApplicationPaths(app());
    config([
        'capell.install.welcome_routes_web_path' => $this->workspace->root . '/routes/web.php',
        'capell.install.welcome_env_path' => $this->workspace->root . '/.env',
    ]);

    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem);
    CapellCore::clearPackages();
    CapellCore::registerPackage(name: 'capell-app/frontend', path: realpath(__DIR__ . '/../../../../tests/fixtures/install-package'));
    CapellCore::getPackage('capell-app/frontend')->scopes = [PackageScopeEnum::Frontend];

    $kernel = resolve(Kernel::class);
    $console = new ReflectionMethod($kernel, 'getArtisan')->invoke($kernel);
    $console->add(new ClosureCommand('capell:frontend-after-install {--apply}', fn (): int => 0));
    $console->add(new ClosureCommand('capell:user {email}', fn (): int => 0));

    $this->install = function (string $routes, bool $demo): string {
        $routesPath = (string) config('capell.install.welcome_routes_web_path');
        File::ensureDirectoryExists(dirname($routesPath));
        File::put($routesPath, $routes);

        $fake = new FakeRunInstallAction;
        $fake->during = function () use ($demo, $fake): void {
            $name = $fake->capturedInput->demoSites[0] ?? 'Capell';
            $site = Site::factory()->withTranslations(siteDomainData: [
                'domain' => 'localhost', 'scheme' => 'http', 'path' => null, 'default' => true,
            ])->create(['name' => $name]);
            $page = fn (string $title, string $slug): Page => Page::factory()->site($site)->home()
                ->withTranslations(data: ['title' => $title, 'content' => '<p>Words of ' . $title . '.</p>'], slug: $slug)
                ->published()->createOne(['meta' => null]);
            $page('Welcome to ' . $name, '/');

            // A theme's demo is a small site of its own beside the home page.
            if ($demo) {
                $page('Village Library', 'village-library');
            }

            if (in_array(InstallPlan::STEP_INSTALL_WELCOME_ROUTE, array_column(InstallPlan::build($fake->capturedInput), 'key'), true)) {
                resolve(WelcomeRouteInstaller::class)->install();
            }
        };
        app()->instance(RunInstallAction::class, $fake);

        // Commands the install calls would replace Artisan's own last output, so it writes into this one.
        $printed = new BufferedOutput;
        $exitCode = Artisan::call('capell:install', [
            '--packages' => 'capell-app/frontend',
            '--url' => 'http://localhost',
            '--admin-email' => 'owner@example.test',
            '--theme' => 'none',
            '--demo' => $demo,
            '--no-interaction' => true,
        ], $printed);
        $output = $printed->fetch();
        expect($exitCode)->toBe(0, $output);

        // The next request boots with the routes the install left in the application.
        require $routesPath;
        $this->routesAfterInstall = File::get($routesPath);
        $this->workspace->restore();

        return $output;
    };
});

afterEach(function (): void {
    CapellCore::clearPackages();
    $this->workspace->restore();
});

it('shows a Capell page that is not named after Laravel at / of a new application', function (bool $demo): void {
    ($this->install)(STOCK_LARAVEL_ROUTES, $demo);

    $this->get('http://localhost/')->assertOk()
        ->assertSee('Welcome to Capell')
        ->assertDontSee('Laravel');
})->with(['with demo content' => [true], 'without' => [false]]);

it('sends people to the address where the demo is', function (): void {
    expect(($this->install)(STOCK_LARAVEL_ROUTES, true))->toContain('http://localhost/village-library');

    $this->get('http://localhost/village-library')->assertOk()->assertSee('Village Library');
});

it('keeps the front page of an application and says where it is and where the demo is', function (): void {
    $output = ($this->install)(APPLICATION_HOME_ROUTES, true);

    expect($this->routesAfterInstall)->toBe(APPLICATION_HOME_ROUTES)
        ->and($output)->toContain('routes/web.php line 7')
        ->toContain('http://localhost/village-library');
    $this->get('http://localhost/')->assertOk()->assertSee('Our own front page');
    $this->get('http://localhost/village-library')->assertOk()->assertSee('Village Library');
});

it('does not speak of a route of the application or of a demo when there is none', function (): void {
    expect(($this->install)(STOCK_LARAVEL_ROUTES, false))
        ->not->toContain('routes/web.php line')
        ->not->toContain('demo content');
});

it('does not say the application answers / when a starter kit left it to Capell', function (): void {
    $settings = dirname((string) config('capell.install.welcome_routes_web_path')) . '/settings.php';
    File::ensureDirectoryExists(dirname($settings));
    File::put($settings, '<?php');

    expect(($this->install)(STARTER_KIT_ROUTES, false))
        ->not->toContain('your application has its own page')
        ->not->toContain("your application's own page")
        ->toContain('http://localhost');

    $this->get('http://localhost/')->assertOk()->assertSee('Welcome to Capell');
});

it('keeps the front page somebody wrote in the welcome view', function (string $view, bool $kept): void {
    File::ensureDirectoryExists(resource_path('views'));
    File::put(resource_path('views/welcome.blade.php'), $view);

    $output = ($this->install)(STOCK_LARAVEL_ROUTES, false);

    expect($this->routesAfterInstall === STOCK_LARAVEL_ROUTES)->toBe($kept)
        ->and(str_contains((string) $output, 'routes/web.php line 5'))->toBe($kept);
})->with([
    'their own page' => ['<h1>Rose Street Bakery</h1>', true],
    'the page Laravel ships' => ['<a href="https://laravel.com/docs">Documentation</a>', false],
]);

it('does not promise its page at / when a panel of the application answers there', function (): void {
    Route::get('/', [Controller::class, 'dashboard'])->name('filament.shop.pages.dashboard');

    expect(preg_replace('/\s+/', ' ', (string) ($this->install)(STOCK_LARAVEL_ROUTES, false)))
        ->not->toContain('ublished at http://localhost')
        ->toContain('another page');
});
