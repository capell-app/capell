<?php

declare(strict_types=1);

use Capell\Core\Actions\GetPluginsAction;
use Capell\Core\Actions\Install\BuildInstallRunResultAction;
use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Actions\Install\InstallFilamentPanelAction;
use Capell\Core\Actions\Install\ResolveInstallFirstPageStatusAction;
use Capell\Core\Actions\Install\RunInstallAction;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\FirstRun\GuidedSetupTrack;
use Capell\Core\Enums\PackageRole;
use Capell\Core\Enums\PackageScopeEnum;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Events\CapellInstalled;
use Capell\Core\Exceptions\NonInteractiveInputRequiredException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\Cli\InstallCacheOptionCatalog;
use Capell\Core\Support\Install\DeveloperToolingInstallationState;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\RemembersInstallPatchDecision;
use Capell\Core\Support\Install\ThemePackageCandidates;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Tests\Feature\Commands\Fixtures\FakeMigrationFilesystem;
use Capell\Core\Tests\Feature\Commands\Fixtures\FakeRunInstallAction;
use Capell\Core\Tests\Feature\Commands\Fixtures\SilentFailureInstallCommand;
use Capell\Core\Tests\Feature\Commands\Fixtures\TestInstallCommand;
use Capell\Frontend\Http\Controllers\PageController;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Fakes\FakeProcess;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Capell\Tests\Support\GeneratedPhpFixture;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Console\Command as LaravelCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

require_once dirname(__DIR__, 5) . '/tests/Support/InstallFilesystemLock.php';

beforeEach(function (): void {
    $this->workspace = new OwnedApplicationPaths(app());
    // The review tables wrap to the terminal; a wide one keeps each value on a single line to assert on.
    putenv('COLUMNS=240');
    ClearCachesAction::clearFake();
    RunInstallAction::clearFake();
    app()->forgetInstance(ProcessFactoryInterface::class);
    preserveTestbenchPackageManifestFilesDuringPackageRemoval();
});

afterEach(function (): void {
    putenv('COLUMNS');
    FakeProcessFactory::verifyBound();
    ClearCachesAction::clearFake();
    RunInstallAction::clearFake();
    app()->forgetInstance(ProcessFactoryInterface::class);
    $this->workspace->restore();
});

// Helper to setup the environment and return the fake filesystem
function setupInstallTest(array $packageNames = ['test'], bool $foundationThemeAvailable = false): array
{
    Storage::fake();
    // Tests drive the plain package checklist unless they configure install suites themselves.
    config(['capell.install.recommendations' => []]);
    bindInstallCommandHermeticProcessFactory();
    CapellCore::clearPackages();
    bindDeveloperToolingInstallationState(false);
    $fakeFileManager = new FakeMigrationFilesystem;
    app()->instance(MigrationFilesystemInterface::class, $fakeFileManager);

    Artisan::registerCommand(new TestInstallCommand('test:install'));

    foreach ($packageNames as $packageName) {
        CapellCore::registerPackage(
            name: $packageName,
            path: realpath(__DIR__ . '/../../../../../tests/fixtures/install-package'),
        );

    }

    // The default theme is whichever package declares the default-theme role; the catalogue lists it.
    bindCachedCatalogue([defaultThemeCatalogueEntry()]);

    if ($foundationThemeAvailable) {
        CapellCore::registerPackage(
            name: 'capell-app/theme-foundation',
            path: realpath(__DIR__ . '/../../../../../tests/fixtures/install-package'),
        );
        CapellCore::getPackage('capell-app/theme-foundation')->declaredRoles = [PackageRole::DefaultTheme];
    }

    if (in_array('capell-app/admin', $packageNames, true)) {
        writeStockInstallTestUserModel();
        writeStockInstallTestAdminPanelProvider();
    }

    return [$fakeFileManager];
}

function bindDeveloperToolingInstallationState(bool $installed): void
{
    app()->instance(DeveloperToolingInstallationState::class, new class($installed) extends DeveloperToolingInstallationState
    {
        public function __construct(private readonly bool $installed) {}

        public function isInstalled(): bool
        {
            return $this->installed;
        }
    });
}

function markInstallTestPackageAsFrontend(string $packageName): void
{
    CapellCore::getPackage($packageName)->scopes = [PackageScopeEnum::Frontend];
    writeStockInstallTestRoutes();
}

function writeStockInstallTestUserModel(): void
{
    $path = base_path('app/Models/User.php');

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use Notifiable;
}
PHP);
}

function writeStockInstallTestAdminPanelProvider(): void
{
    $path = base_path('app/Providers/Filament/AdminPanelProvider.php');

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use Filament\Panel;
use Filament\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login();
    }
}
PHP);
}

function writeStockInstallTestFrontendAssets(): void
{
    foreach ([
        base_path('resources/css/app.css') => 'body { color: inherit; }',
        base_path('resources/js/app.js') => 'console.log("capell");',
    ] as $assetPath => $contents) {
        if (! is_dir(dirname($assetPath))) {
            mkdir(dirname($assetPath), 0755, true);
        }

        file_put_contents($assetPath, $contents);
    }
}

function writeStockInstallTestRoutes(): void
{
    $path = base_path('routes/web.php');

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, <<<'PHP'
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});
PHP);
}

function writeNamedWelcomeInstallTestRoutes(): void
{
    $path = base_path('routes/web.php');

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, <<<'PHP'
<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('/', \Capell\Frontend\Http\Controllers\PageController::class)->name('home');
PHP);
}

function registerInstallTestFilamentInstallCommand(): void
{
    // Resolve the lazy Filament command map before adding the fixture command so
    // a later Artisan::all() call cannot replace it with the real interactive command.
    Artisan::all();

    Artisan::registerCommand(new class extends LaravelCommand
    {
        protected $signature = 'filament:install {--panels}';

        public function handle(): int
        {
            writeStockInstallTestAdminPanelProvider();
            $this->line('Filament panel installed');

            return Command::SUCCESS;
        }
    });
}

// Helper to create a user
function createTestUser(): User
{
    return User::factory()->state(['name' => 'Test User', 'email' => 'test@example.com'])->create();
}

function dropUsersTableForInstallTest(): void
{
    Schema::disableForeignKeyConstraints();

    try {
        Schema::dropIfExists('users');
    } finally {
        Schema::enableForeignKeyConstraints();
    }
}

// Helper to bind a FakeRunInstallAction to the container and return it
function bindFakeRunInstallAction(): FakeRunInstallAction
{
    $fake = new FakeRunInstallAction;
    app()->instance(RunInstallAction::class, $fake);

    return $fake;
}

function registerInstallTestFrontendCommand(int $exitCode): void
{
    $kernel = resolve(Kernel::class);
    $artisan = new ReflectionMethod($kernel, 'getArtisan')->invoke($kernel);
    $artisan->add(new ClosureCommand('capell:frontend-after-install {--apply}', fn (): int => $exitCode));
}

function installCommandFakeProcessResult(bool $wasSuccessful, string $output = '', string $errorOutput = ''): ProcessResult
{
    $result = Mockery::mock(ProcessResult::class);
    $result->shouldReceive('successful')->andReturn($wasSuccessful);
    $result->shouldReceive('errorOutput')->andReturn($errorOutput);
    $result->shouldReceive('output')->andReturn($output);

    return $result;
}

function bindInstallCommandRemoveInstallerProcessFactory(?Closure $beforeMake = null): void
{
    preserveTestbenchPackageManifestFilesDuringPackageRemoval();

    $removal = [...capellComposerArgv(), 'remove', 'capell-app/installer', '--no-interaction', '--no-scripts', '--no-plugins', '--no-audit', '--no-progress'];

    FakeProcessFactory::bind()
        ->expect(static fn (array $argv, ?string $cwd): bool => $argv === $removal && is_string($cwd))
        ->push(
            output: 'Package capell-app/installer removed',
            onRun: static function (FakeProcess $process): void {
                expect($process->getEnv())->toMatchArray(['GIT_CONFIG_KEY_0' => 'safe.directory', 'GIT_CONFIG_VALUE_0' => '*'])
                    ->and($process->getTimeout())->toEqual(capellComposerTimeoutSeconds());
            },
            onMake: $beforeMake,
        );
}

/** @param array<int, string> $packages */
/**
 * Install tests must never reach real Composer or npm. Selecting the Foundation
 * theme without registering it makes the install run a Composer dry-run
 * preflight; answer that as successful here, and let any other command fail
 * loudly through the shared fake rather than resolving packages over the network. A
 * test that needs different process behaviour binds its own fake afterwards.
 */
function bindInstallCommandHermeticProcessFactory(): void
{
    FakeProcessFactory::bind()
        ->expect(static fn (array $argv): bool => array_slice($argv, 0, 3) === ['composer', 'require', '--dry-run'], times: null)
        ->byDefault(output: 'Dry run ok');
}

function bindInstallCommandPreflightProcessFactory(
    bool $successful = true,
    string $output = 'Dry run ok',
    string $errorOutput = '',
    ?Closure $beforeRun = null,
    array $packages = ['capell-app/admin'],
): void {
    $dryRun = [
        'composer',
        'require',
        '--dry-run',
        '--no-interaction',
        '--prefer-dist',
        '--with-all-dependencies',
        ...array_map(
            fn (string $package): string => app()->isLocal() ? $package . ':*' : $package,
            $packages,
        ),
    ];

    FakeProcessFactory::bind()
        ->expect(static fn (array $argv, ?string $cwd, ?array $environment): bool => $argv === $dryRun && is_string($cwd) && is_array($environment))
        ->push(
            exitCode: $successful ? 0 : 1,
            output: $output,
            errorOutput: $errorOutput,
            onRun: static function (FakeProcess $process) use ($beforeRun): void {
                expect($process->getTimeout())->toEqual(600);
                $beforeRun?->__invoke();
            },
        );
}

function bindInstallCommandFilamentPanelProcessFactory(bool $successful = true, string $output = 'Filament panel installed', string $errorOutput = ''): void
{
    FakeProcessFactory::bind()
        ->expect(static fn (array $argv, ?string $cwd, ?array $environment): bool => $argv === [PHP_BINARY, 'artisan', 'filament:install', '--panels', '--no-interaction']
            && is_string($cwd)
            && is_array($environment))
        ->push(
            exitCode: $successful ? 0 : 1,
            output: $output,
            errorOutput: $errorOutput,
            onRun: static function (FakeProcess $process) use ($successful): void {
                expect($process->getTimeout())->toEqual(300);

                if ($successful) {
                    writeStockInstallTestAdminPanelProvider();
                }
            },
        );
}

it('returns SUCCESS immediately when --no-side-effects is passed', function (): void {
    setupInstallTest();

    $exitCode = Artisan::call('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--no-side-effects' => true,
    ]);

    expect($exitCode)->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('You are about to install Capell with side effects disabled.');
});

it('refuses --fresh when --production is set and does not invoke the install action', function (): void {
    setupInstallTest();
    $fake = bindFakeRunInstallAction();

    $exitCode = Artisan::call('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--production' => true,
        '--fresh' => 'force',
    ]);

    expect($exitCode)->toBe(Command::FAILURE)
        ->and(Artisan::output())->toContain('Refusing --fresh in --production mode')
        ->and($fake->callCount)->toBe(0);
});

it('prints the install plan and exits without running steps', function (): void {
    setupInstallTest();
    CapellCore::getPackage('test')->setupCommand = 'test:install';
    CapellCore::getPackage('test')->demoCommand = 'test:install';
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--demo' => true,
        '--fresh' => true,
        '--plan' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Capell Install Plan')
        ->expectsOutputToContain('Set up')
        ->expectsOutputToContain('Demo content for')
        ->expectsOutputToContain('Run Capell health summary')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(0)
        ->and(Site::query()->count())->toBe(0);
});

it('includes an explicitly requested asset build in a plan without applying it', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://example.test',
        '--build-assets' => true,
        '--plan' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Install frontend dependencies and build assets')
        ->assertSuccessful();

    expect($fake->callCount)->toBe(0);
});

it('names the exception and the next safe action when an install failure has no message', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();
    $fake->throwable = new RuntimeException('');

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Capell installation failed.')
        ->expectsOutputToContain(RuntimeException::class)
        ->expectsOutputToContain('php artisan capell:doctor')
        ->assertExitCode(Command::FAILURE);
});

it('says nothing was changed and how to continue when fresh install confirmation is declined', function (): void {
    setupInstallTest();
    bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--fresh' => true,
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'no')
        ->expectsOutputToContain('Your data has not been changed')
        ->expectsOutputToContain('decline the fresh install')
        ->assertExitCode(Command::FAILURE);
});

it('renders install failures once and exits cleanly', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();
    $fake->throwable = new RuntimeException('Setup command failed because permissions are unavailable.');

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Capell installation failed.')
        ->expectsOutputToContain('Setup command failed because permissions are unavailable.')
        ->doesntExpectOutputToContain('Exception')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(1);
});

it('stops installation before cache clearing and handoff when filament upgrade fails', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();
    ClearCachesAction::shouldRun()->never();
    $upgradeCalls = 0;
    Artisan::registerCommand(Artisan::command('filament:upgrade', function () use (&$upgradeCalls): int {
        $upgradeCalls++;
        $this->error('Filament assets could not be published.');

        return 23;
    }));
    $handoffPath = storage_path('framework/testing/failed-filament-handoff.json');
    $output = new BufferedOutput;

    try {
        $exitCode = Artisan::call('capell:install', [
            '--packages' => 'test',
            '--url' => 'https://example.test',
            '--user' => 'test@example.com',
            '--clear-cache' => true,
            '--theme' => 'foundation',
            '--no-interaction' => true,
            '--handoff-json' => $handoffPath,
        ], $output);

        $renderedOutput = $output->fetch();
        expect($upgradeCalls)->toBe(1)
            ->and($exitCode)->toBe(Command::FAILURE)
            ->and($renderedOutput)->toContain('Capell installation failed.')
            ->toContain("Artisan command 'filament:upgrade' failed with exit code 23.")
            ->toContain('Filament assets could not be published.')
            ->and($fake->callCount)->toBe(1)
            ->and(file_exists($handoffPath))->toBeFalse();
    } finally {
        if (is_file($handoffPath)) {
            unlink($handoffPath);
        }
    }
});

it('stops installation before finalisation when a required cache command fails', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();
    Artisan::all();
    Artisan::registerCommand(Artisan::command('capell:package-cache', function (): int {
        $this->error('Package cache could not be rebuilt.');

        return 19;
    }));
    $handoffPath = storage_path('framework/testing/failed-cache-handoff.json');
    $output = new BufferedOutput;

    try {
        $exitCode = Artisan::call('capell:install', [
            '--packages' => 'test',
            '--url' => 'https://example.test',
            '--user' => 'test@example.com',
            '--clear-cache' => true,
            '--theme' => 'foundation',
            '--no-interaction' => true,
            '--no-frontend-build' => true,
            '--handoff-json' => $handoffPath,
        ], $output);

        $renderedOutput = $output->fetch();
        expect($exitCode)->toBe(Command::FAILURE)
            ->and($renderedOutput)->toContain('Capell installation failed.')
            ->toContain('Unable to clear capell:package-cache; Package cache could not be rebuilt.')
            ->not->toContain('Machine-readable install handoff written.')
            ->and($fake->callCount)->toBe(1)
            ->and(file_exists($handoffPath))->toBeFalse();
    } finally {
        if (is_file($handoffPath)) {
            unlink($handoffPath);
        }
    }
});

it('returns FAILURE when the specified user email does not exist', function (): void {
    setupInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'nonexistent@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('attempts filament installation non-interactively when admin is selected without an installed filament panel', function (): void {
    setupInstallTest(['capell-app/admin']);
    unlink(base_path('app/Providers/Filament/AdminPanelProvider.php'));
    bindInstallCommandFilamentPanelProcessFactory(false, '', 'filament:install is unavailable.');
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/admin',
        '--url' => 'https://example.test',
        '--name' => 'Test User',
        '--email' => 'test@example.com',
        '--password' => 'password',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Failed to scaffold Filament panel: filament:install is unavailable.')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('exits when filament installation is declined for the admin package', function (): void {
    setupInstallTest(['capell-app/admin']);
    unlink(base_path('app/Providers/Filament/AdminPanelProvider.php'));
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/admin',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Create the required Filament admin panel during installation?', 'no')
        ->expectsOutput('Filament must be installed before installing the Capell admin package.')
        ->expectsOutputToContain('filament:install --panels')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('never exits with a failure without telling the developer what to do next', function (): void {
    setupInstallTest();
    Artisan::registerCommand(new SilentFailureInstallCommand);

    artisanCommand('capell:install', ['--no-interaction' => true])
        ->expectsOutputToContain('stopped before it finished')
        ->expectsOutputToContain('php artisan capell:doctor')
        ->assertExitCode(Command::FAILURE);
});

it('explains a Filament panel setup failure that has no message', function (): void {
    setupInstallTest(['capell-app/admin']);
    createTestUser();
    unlink(base_path('app/Providers/Filament/AdminPanelProvider.php'));
    $fake = bindFakeRunInstallAction();
    InstallFilamentPanelAction::mock()->shouldReceive('handle')->andThrow(new RuntimeException(''));

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/admin',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('The Filament admin panel could not be prepared.')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('builds correct InstallInputData and delegates to RunInstallAction without cache selections', function (): void {
    setupInstallTest();
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->siteUrl)->toBe('https://example.test')
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->cachesToClear)->toBe([])
        ->and($fake->capturedInput->generateSitemap)->toBeFalse()
        ->and($fake->capturedInput->generateStaticSite)->toBeFalse()
        ->and($fake->capturedInput->demoContent)->toBeFalse();
});

it('dispatches CapellInstalled with the resolved spec path when --spec is given', function (): void {
    setupInstallTest();
    createTestUser();
    bindFakeRunInstallAction();

    Event::fake([CapellInstalled::class]);

    $specPath = tempnam(sys_get_temp_dir(), 'capell-core-spec-') . '.json';
    file_put_contents($specPath, json_encode([
        'site' => ['name' => 'Fixture Site'],
        'theme' => ['key' => 'default'],
        'pages' => [[
            'name' => 'Home',
            'slug' => 'home',
            'title' => 'Home',
            'pageType' => 'default',
        ]],
    ], JSON_THROW_ON_ERROR));

    try {
        artisanCommand('capell:install', [
            '--packages' => 'test',
            '--url' => 'https://example.test',
            '--user' => 'test@example.com',
            '--theme' => 'foundation',
            '--clear-cache' => true,
            '--spec' => $specPath,
        ])
            ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
            ->expectsConfirmation('Build production frontend assets now?', 'no')
            ->expectsConfirmation('Install Capell with these settings?', 'yes')
            ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
            ->assertExitCode(Command::SUCCESS);
    } finally {
        @unlink($specPath);
    }

    Event::assertDispatched(
        CapellInstalled::class,
        fn (CapellInstalled $event): bool => $event->specPath === realpath($specPath) || $event->specPath === $specPath,
    );
});

it('does not dispatch CapellInstalled when --spec is omitted', function (): void {
    setupInstallTest();
    createTestUser();
    bindFakeRunInstallAction();

    Event::fake([CapellInstalled::class]);

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--theme' => 'foundation',
        '--clear-cache' => true,
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    Event::assertNotDispatched(CapellInstalled::class);
});

it('can remove the installer package at the end of an interactive install', function (): void {
    setupInstallTest(['test', 'capell-app/installer'], foundationThemeAvailable: true);
    createTestUser();
    bindInstallCommandRemoveInstallerProcessFactory();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Remove the browser installer package after a successful install?', 'yes')
        ->expectsOutput('Capell installer package removed successfully.')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1);
});

it('installs filament for the admin package before completing and removing the installer', function (): void {
    setupInstallTest(['capell-app/admin', 'capell-app/installer'], foundationThemeAvailable: true);
    unlink(base_path('app/Providers/Filament/AdminPanelProvider.php'));
    createTestUser();
    registerInstallTestFilamentInstallCommand();
    $fake = bindFakeRunInstallAction();
    bindInstallCommandRemoveInstallerProcessFactory(function () use ($fake): void {
        expect($fake->callCount)->toBe(1);
    });
    artisanCommand('capell:install', [
        '--packages' => 'capell-app/admin',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Create the required Filament admin panel during installation?', 'yes')
        ->expectsOutput('Filament panel installed')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Remove the browser installer package after a successful install?', 'yes')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsOutput('Capell installer package removed successfully.')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->packages)->toBe(['capell-app/admin', 'capell-app/theme-foundation'])
        ->and(file_exists(base_path('app/Providers/Filament/AdminPanelProvider.php')))->toBeTrue();
});

it('treats a selected but uninstalled admin package as an install-time composer package', function (): void {
    setupInstallTest(['capell-app/installer']);
    writeStockInstallTestUserModel();
    $existingUser = createTestUser();
    $fake = bindFakeRunInstallAction();
    $composerJson = file_get_contents(base_path('composer.json'));
    bindInstallCommandPreflightProcessFactory(beforeRun: function () use ($fake): void {
        expect($fake->callCount)->toBe(0);

        file_put_contents(base_path('composer.json'), '{"name":"capell/preflight-mutated"}');
    });

    $exitCode = Artisan::call('capell:install', [
        '--packages' => 'capell-app/admin',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'none',
        '--no-interaction' => true,
    ]);

    $patchedUser = GeneratedPhpFixture::load(base_path('app/Models/User.php'), Authenticatable::class);
    $patchedUser->setRawAttributes($existingUser->getAttributes());
    $patchedUser->exists = true;

    $originalMorphMap = Relation::morphMap();
    $originalAuthModel = config('auth.providers.users.model');
    Relation::morphMap(['patched-user' => $patchedUser::class]);
    config(['auth.providers.users.model' => $patchedUser::class]);
    try {
        $patchedUser->assignRole(Role::findOrCreate('installer-test-role', 'web'));

        expect($exitCode)->toBe(Command::SUCCESS)
            ->and($fake->callCount)->toBe(1)
            ->and(file_get_contents(base_path('composer.json')))->toBe($composerJson)
            ->and($patchedUser->hasRole('installer-test-role'))->toBeTrue()
            ->and($fake->capturedInput->packages)->toBe([])
            ->and($fake->capturedInput->extraPackages)->toBe(['capell-app/admin']);
    } finally {
        Relation::morphMap($originalMorphMap, false);
        config(['auth.providers.users.model' => $originalAuthModel]);
    }
});

it('fails before running the install when selected install-time packages cannot be composer required', function (): void {
    setupInstallTest(['capell-app/installer']);
    createTestUser();
    $fake = bindFakeRunInstallAction();
    bindInstallCommandPreflightProcessFactory(false, '', 'Package capell-app/admin was not found.');

    $exitCode = Artisan::call('capell:install', [
        '--packages' => 'capell-app/admin',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'none',
        '--no-interaction' => true,
    ]);

    $output = Artisan::output();

    expect($exitCode)->toBe(Command::FAILURE)
        ->and($fake->callCount)->toBe(0)
        ->and($output)->toContain('Capell installation failed.')
        ->and($output)->toContain('Selected packages cannot be installed via Composer [capell-app/admin]: Composer could not find a selected package.')
        ->and($output)->toContain('Package capell-app/admin was not found.');
});

it('does not remove the installer package when the install fails', function (): void {
    setupInstallTest(['test', 'capell-app/installer'], foundationThemeAvailable: true);
    createTestUser();
    FakeProcessFactory::bind()->expect(static fn (): bool => false, times: 0);
    $fake = bindFakeRunInstallAction();
    $fake->throwable = new RuntimeException('Package setup failed.');

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Remove the browser installer package after a successful install?', 'yes')
        ->expectsOutputToContain('Capell installation failed.')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(1);
});

it('can remove the installer package after a successful non-interactive install when requested', function (): void {
    setupInstallTest(['test', 'capell-app/installer'], foundationThemeAvailable: true);
    createTestUser();
    bindInstallCommandRemoveInstallerProcessFactory();
    $fake = bindFakeRunInstallAction();

    $exitCode = Artisan::call('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--remove-installer' => true,
        '--no-interaction' => true,
    ]);

    expect($exitCode)->toBe(Command::SUCCESS)
        ->and($fake->callCount)->toBe(1);
});

it('emits a redacted install handoff and writes its machine-readable artifact', function (): void {
    setupInstallTest(['test']);
    createTestUser();
    bindFakeRunInstallAction();
    $relativePath = 'storage/framework/testing/capell-install-handoff.json';
    $absolutePath = base_path($relativePath);

    if (is_file($absolutePath)) {
        unlink($absolutePath);
    }

    try {
        artisanCommand('capell:install', [
            '--packages' => 'test',
            '--url' => 'https://operator:secret@example.test/?token=private#fragment',
            '--user' => 'test@example.com',
            '--clear-cache' => true,
            '--theme' => 'foundation',
            '--handoff-json' => $relativePath,
            '--no-interaction' => true,
            '--no-frontend-build' => true,
        ])
            ->expectsOutputToContain('Installation complete')
            ->expectsOutputToContain('Machine-readable install handoff written.')
            ->assertExitCode(Command::SUCCESS);
        $handoff = json_decode((string) file_get_contents($absolutePath), true, flags: JSON_THROW_ON_ERROR);

        expect($handoff['schemaVersion'])->toBe(1)
            ->and($handoff['status'])->toBe('completed')
            ->and($handoff['urls']['public'])->toBe('https://example.test/')
            ->and($handoff['publicImpact']['accountConnection'])->toBe('not_required')
            ->and($handoff['publicImpact']['telemetrySubmission'])->toBe('not_performed');
    } finally {
        if (is_file($absolutePath)) {
            unlink($absolutePath);
        }
    }
});

it('leaves the installer package installed when removal is declined', function (): void {
    setupInstallTest(['test', 'capell-app/installer'], foundationThemeAvailable: true);
    createTestUser();
    FakeProcessFactory::bind()->expect(static fn (): bool => false, times: 0);
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Remove the browser installer package after a successful install?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1);
});

it('prompts for packages when no --packages option is given', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'capell-app/marketplace',
    ]);
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/marketplace',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->freshInstall)->toBeFalse()
        ->and($fake->capturedInput->demoContent)->toBeFalse()
        ->and($fake->capturedInput->packages)->toBe([
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/marketplace',
        ]);
});

it('remembers a declined theme prompt only once the install proceeds', function (bool $proceed): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'capell-app/marketplace',
    ]);
    createTestUser();
    $fake = bindFakeRunInstallAction();
    $context = new InstallPatchContext(['capell-app/admin'], true);
    $declined = static fn (): bool => collect(resolve(InstallPatchRegistry::class)->patchesFor($context))
        ->pluck('patch')
        ->contains(fn ($patch): bool => $patch instanceof RemembersInstallPatchDecision && $patch->declined());

    expect($declined())->toBeFalse();

    $command = artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/marketplace',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', $proceed ? 'yes' : 'no');

    if ($proceed) {
        $command->expectsConfirmation('Would you like to star our repo on GitHub?', 'no');
    }

    $command->assertExitCode(Command::SUCCESS)->run();

    expect($fake->callCount)->toBe($proceed ? 1 : 0)
        ->and($declined())->toBe($proceed);
})->with([
    'install confirmed' => true,
    'install cancelled' => false,
]);

it('leads the interactive review with the essentials and collapses the step list', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'capell-app/marketplace',
    ]);
    createTestUser();
    bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/marketplace',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsOutputToContain('What you are setting up')
        ->expectsOutputToContain('Also happening along the way')
        ->expectsOutputToContain('steps will run in order. Run capell:install --plan to list them without installing.')
        ->doesntExpectOutputToContain('will delete every table')
        ->doesntExpectOutputToContain('Execution steps')
        ->doesntExpectOutputToContain('Run preflight checks')
        ->expectsConfirmation('Install Capell with these settings?', 'no')
        ->assertExitCode(Command::SUCCESS);
});

it('summarises the steps of a non-interactive install instead of printing them before they run', function (): void {
    setupInstallTest(['test']);
    $fake = bindFakeRunInstallAction();
    $output = new BufferedOutput;

    $exit = Artisan::call('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--fresh' => 'force',
        '--name' => 'CI Admin',
        '--email' => 'ci-build@example.test',
        '--password' => 'password123',
        '--clear-cache' => true,
        '--no-frontend-build' => true,
        '--no-interaction' => true,
    ], $output);
    $text = $output->fetch();

    expect($exit)->toBe(Command::SUCCESS)
        ->and($text)->toContain('steps will run in order. Run capell:install --plan to list them without installing.')
        ->and($text)->not->toContain('Run preflight checks')
        ->and($text)->toContain('<ci-build@example.test>')
        ->and($text)->toContain('This install will delete every table and all data in')
        ->and($fake->callCount)->toBe(1);
});

it('lists every step of a real install when it runs verbosely', function (): void {
    setupInstallTest(['test']);
    bindFakeRunInstallAction();
    $output = new BufferedOutput(BufferedOutput::VERBOSITY_VERBOSE);

    Artisan::call('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--fresh' => 'force',
        '--name' => 'CI Admin',
        '--email' => 'ci-build@example.test',
        '--password' => 'password123',
        '--clear-cache' => true,
        '--no-frontend-build' => true,
        '--no-interaction' => true,
    ], $output);
    $text = $output->fetch();

    expect($text)->toContain('Capell Install Plan')
        ->and($text)->toContain('Run preflight checks')
        ->and($text)->not->toContain('to list them without installing');
});

it('keeps both review tables the same width when the database path is longer than the terminal', function (): void {
    setupInstallTest(['capell-app/core']);
    bindFakeRunInstallAction();
    putenv('COLUMNS=80');
    $original = config('database.default');
    $path = storage_path('framework/testing/' . str_repeat('a-very-long-directory-name/', 6) . 'database.sqlite');
    config([
        'database.default' => 'long-sqlite',
        'database.connections.long-sqlite' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true],
    ]);
    $output = new BufferedOutput;

    try {
        Artisan::call('capell:install', [
            '--plan' => true,
            '--package-mode' => 'custom',
            '--packages' => 'capell-app/core',
            '--url' => 'https://example.test',
            '--name' => 'CI Admin',
            '--email' => 'ci-build@example.test',
            '--password' => 'password123',
            '--no-interaction' => true,
        ], $output);
    } finally {
        config(['database.default' => $original]);
        DB::purge('long-sqlite');
    }

    $lines = array_values(array_filter(explode("\n", $output->fetch()), fn (string $line): bool => str_starts_with($line, '│') || str_starts_with($line, '┌') || str_starts_with($line, '└')));
    $widths = array_unique(array_map(mb_strwidth(...), $lines));

    expect($lines)->not->toBeEmpty()
        ->and($widths)->toHaveCount(1)
        ->and(max($widths))->toBeLessThanOrEqual(80);
});

it('keeps the review tables inside a narrow terminal', function (): void {
    setupInstallTest(['test']);
    bindFakeRunInstallAction();
    putenv('COLUMNS=70');
    $output = new BufferedOutput;

    Artisan::call('capell:install', [
        '--plan' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--name' => 'CI Admin',
        '--email' => 'ci-build@example.test',
        '--password' => 'password123',
        '--no-interaction' => true,
    ], $output);

    $lines = array_filter(explode("\n", $output->fetch()), fn (string $line): bool => str_starts_with($line, '│') || str_starts_with($line, '┌'));

    expect($lines)->not->toBeEmpty()
        ->and(array_filter($lines, fn (string $line): bool => mb_strwidth($line) > 70))->toBeEmpty();
});

it('describes each package in the checklist so newcomers can see what they add', function (): void {
    setupInstallTest(['vendor/described', 'vendor/undescribed']);
    CapellCore::getPackage('vendor/described')->description = 'Adds a described feature to your site.';

    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsChoice('Would you like to install any extra extensions?', ['vendor/described', 'vendor/undescribed'], [
            'vendor/described' => 'Described — Adds a described feature to your site.',
            'vendor/undescribed' => 'Undescribed',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->packages)->toBe(['vendor/described', 'vendor/undescribed']);
});

function configureInstallSuiteForTest(bool $demo = false): void
{
    config(['capell.install.recommendations' => [
        'site' => [
            'label' => 'Test site',
            'description' => 'A site for testing.',
            'packages' => ['capell-app/admin', 'capell-app/frontend'],
            'recommended' => [
                'capell-app/form-builder' => 'Forms with an inbox.',
                'unknown/ghost' => 'Not installable anywhere.',
            ],
            'optional' => ['capell-app/newsletter' => 'Collect subscribers.'],
            'theme' => 'default',
            'demo' => $demo,
        ],
    ]]);

    GetPluginsAction::mock()->shouldReceive('handle')->andReturn(collect([
        'capell-app/form-builder' => new PackageData(name: 'capell-app/form-builder', type: PackageTypeEnum::Plugin, isPaid: false),
        'capell-app/newsletter' => new PackageData(name: 'capell-app/newsletter', type: PackageTypeEnum::Plugin, isPaid: false),
        'capell-app/theme-foundation' => new PackageData(name: 'capell-app/theme-foundation', type: PackageTypeEnum::Theme, themeKey: 'default', declaredRoles: [PackageRole::DefaultTheme]),
        'capell-app/events' => new PackageData(name: 'capell-app/events', type: PackageTypeEnum::Plugin, description: 'Recurring events.', tier: 'free'),
    ]));
}

it('turns a chosen suite into installed packages plus Composer downloads for extensions not installed yet', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace']);
    CapellCore::getPackage('capell-app/marketplace')->requirements = ['capell-app/admin', 'capell-app/core'];
    configureInstallSuiteForTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
    ])
        ->expectsQuestion('What are you building?', 'site')
        ->expectsChoice('Recommended for Test site', ['capell-app/form-builder'], [
            'capell-app/form-builder' => 'Form Builder — Forms with an inbox. [Free]',
        ])
        ->expectsQuestion('Optional extras for Test site', ['capell-app/newsletter'])
        ->expectsConfirmation('Search for more extensions?', 'no')
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsOutputToContain('• capell-app/form-builder')
        ->expectsOutputToContain('• Composer also resolves required dependencies; these may change composer.json and composer.lock')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->packages)->toEqualCanonicalizing(['capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace'])
        ->and($fake->capturedInput->extraPackages)->toContain('capell-app/form-builder', 'capell-app/newsletter')
        ->and($fake->capturedInput->extraPackages)->not->toContain('unknown/ghost')
        ->and($fake->capturedInput->demoContent)->toBeFalse();
});

it('lets the user search the catalogue for an extension the suite did not suggest', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace']);
    configureInstallSuiteForTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
    ])
        ->expectsQuestion('What are you building?', 'site')
        ->expectsQuestion('Recommended for Test site', ['capell-app/form-builder'])
        ->expectsQuestion('Optional extras for Test site', [])
        ->expectsConfirmation('Search for more extensions?', 'yes')
        ->expectsSearch(
            'Search extensions by name or by what they do',
            ['capell-app/events'],
            'recurring',
            ['capell-app/events' => 'Events — Recurring events. [Free]'],
        )
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->extraPackages)->toContain('capell-app/form-builder', 'capell-app/events')
        ->and($fake->capturedInput->extraPackages)->not->toContain('capell-app/newsletter');
});

it('lists every candidate when the search is submitted empty, as the non-interactive fallback does on Windows', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace']);
    configureInstallSuiteForTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
    ])
        ->expectsQuestion('What are you building?', 'site')
        ->expectsQuestion('Recommended for Test site', [])
        ->expectsQuestion('Optional extras for Test site', [])
        ->expectsConfirmation('Search for more extensions?', 'yes')
        ->expectsSearch(
            'Search extensions by name or by what they do',
            ['capell-app/events'],
            null,
            [
                'capell-app/events' => 'Events — Recurring events. [Free]',
                'capell-app/form-builder' => 'Form Builder [Free]',
                'capell-app/newsletter' => 'Newsletter [Free]',
            ],
        )
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->extraPackages)->toContain('capell-app/events');
});

it('lets a fresh reinstall search for an extension that is installed now but about to be wiped', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace', 'vendor/reselect']);
    CapellCore::getPackage('vendor/reselect')->description = 'Reselectable extension.';
    CapellCore::forcePackageInstalled('vendor/reselect');
    configureInstallSuiteForTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--fresh' => true,
        '--clear-cache' => true,
    ])
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->expectsQuestion('What are you building?', 'site')
        ->expectsQuestion('Recommended for Test site', [])
        ->expectsQuestion('Optional extras for Test site', [])
        ->expectsConfirmation('Search for more extensions?', 'yes')
        ->expectsSearch(
            'Search extensions by name or by what they do',
            ['vendor/reselect'],
            'reselect',
            ['vendor/reselect' => 'Reselect — Reselectable extension. [Licence status unavailable; Already downloaded]'],
        )
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsQuestion('Name', 'Fresh Admin')
        ->expectsQuestion('Email', 'fresh@example.test')
        ->expectsQuestion('Password', 'password')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->packages)->toContain('vendor/reselect');
});

it('does not opt a fresh install into the known-credentials demo path when the suite includes demo content', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace']);
    configureInstallSuiteForTest(demo: true);
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--fresh' => true,
        '--clear-cache' => true,
    ])
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->expectsQuestion('What are you building?', 'site')
        ->expectsQuestion('Recommended for Test site', [])
        ->expectsQuestion('Optional extras for Test site', [])
        ->expectsConfirmation('Search for more extensions?', 'no')
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsQuestion('Name', 'Fresh Admin')
        ->expectsQuestion('Email', 'fresh@example.test')
        ->expectsQuestion('Password', 'password')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->demoContent)->toBeFalse()
        ->and($fake->capturedInput->newUser?->email)->toBe('fresh@example.test');
});

it('does not ask what is being built for unattended or recommendation-driven installs', function (array $arguments): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace']);
    configureInstallSuiteForTest();
    createTestUser();
    bindFakeRunInstallAction();

    $command = artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        ...$arguments,
    ]);

    if (! array_key_exists('--no-interaction', $arguments)) {
        $command
            ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
            ->expectsConfirmation('Build production frontend assets now?', 'no')
            ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
            ->expectsConfirmation('Install Capell with these settings?', 'yes')
            ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no');
    }

    $command->doesntExpectOutputToContain('What are you building?')->assertExitCode(Command::SUCCESS);
})->with([
    'unattended' => [['--no-interaction' => true, '--no-frontend-build' => true, '--theme' => 'foundation']],
    'a named recommendation' => [['--recommendation' => 'site', '--theme' => 'foundation']],
]);

it('falls back to the plain package checklist when the user will choose their own packages', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace']);
    configureInstallSuiteForTest();
    createTestUser();
    bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What are you building?', '__custom')
        ->expectsQuestion('What core Capell packages should be installed?', ['capell-app/admin', 'capell-app/frontend'])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'no')
        ->assertExitCode(Command::SUCCESS);
});

it('does not ask what is being built when the package list was already decided on the command line', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace']);
    configureInstallSuiteForTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--packages' => 'capell-app/admin,capell-app/frontend',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->extraPackages)->not->toContain('capell-app/form-builder');
});

it('allows packages to be skipped from the package checklist', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'capell-app/marketplace',
    ]);
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toBe([
            'capell-app/admin',
        ]);
});

it('allows custom package selection to install no packages', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
    ]);
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--package-mode' => 'custom',
        '--packages' => '',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'none',
    ])
        ->expectsOutput('No packages selected.')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toBe([]);
});

it('allows related packages to be selected from the package checklist', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'capell-app/admin-extra',
        'capell-app/frontend-extra',
    ]);
    CapellCore::getPackage('capell-app/admin-extra')->requirements = ['capell-app/admin'];
    CapellCore::getPackage('capell-app/frontend-extra')->requirements = ['capell-app/frontend'];
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'capell-app/admin-extra',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toBe([
            'capell-app/admin',
            'capell-app/admin-extra',
        ]);
});

it('selects packages from the interactive package checklist', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'vendor/composer-installed-plugin',
    ]);
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'vendor/composer-installed-plugin',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toBe([
            'capell-app/admin',
            'capell-app/frontend',
            'vendor/composer-installed-plugin',
        ]);
});

it('preselects available packages in the interactive extra package checklist', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'vendor/composer-installed-plugin',
        'vendor/support-plugin',
    ]);
    CapellCore::getPackage('vendor/support-plugin')->visibility = 'support';
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'vendor/composer-installed-plugin',
            'vendor/support-plugin',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toBe([
            'capell-app/admin',
            'capell-app/frontend',
            'vendor/composer-installed-plugin',
            'vendor/support-plugin',
        ]);
});

it('logs package selection defaults when install package selection debugging is enabled', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'vendor/composer-installed-plugin',
    ]);
    createTestUser();
    bindFakeRunInstallAction();
    config()->set('capell.install.debug_package_selection', true);
    Log::spy();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'vendor/composer-installed-plugin',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    Log::getFacadeRoot()->shouldHaveReceived('debug')
        ->with(
            'capell.install.package-selection: prompting for extra packages',
            Mockery::on(fn (array $context): bool => $context['options'] === ['vendor/composer-installed-plugin']
                && $context['default'] === ['vendor/composer-installed-plugin']
                && $context['interactive'] === true
                && $context['packages_option'] === null
                && $context['demo_option'] === false),
        )
        ->once();
});

it('preselects demo packages in the interactive extra package checklist for demo installs', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'vendor/demo-package',
    ]);
    CapellCore::getPackage('vendor/demo-package')->demo = true;
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--demo' => true,
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'vendor/demo-package',
        ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toContain('vendor/demo-package');
});

it('allows demo packages to be deselected from the interactive extra package checklist', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'vendor/demo-package',
    ]);
    CapellCore::getPackage('vendor/demo-package')->demo = true;
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--demo' => true,
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->packages)->not->toContain('vendor/demo-package');
});

it('keeps theme packages out of the interactive package checklist', function (): void {
    setupInstallTest([
        'capell-app/admin',
        'capell-app/frontend',
        'capell-app/theme-corporate',
    ]);
    CapellCore::getPackage('capell-app/theme-corporate')->type = PackageTypeEnum::Theme;
    CapellCore::getPackage('capell-app/theme-corporate')->themeKey = 'corporate';
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toContain(
            'capell-app/admin',
            'capell-app/frontend',
        );
});

it('selects every registered package when --all-packages is given', function (): void {
    setupInstallTest([
        'capell-app/admin',
        'capell-app/frontend',
        'capell-app/welcome-tour',
        'vendor/composer-installed-plugin',
    ]);
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();
    bindInstallCommandPreflightProcessFactory(packages: [
        'capell-app/marketplace',
        'capell-app/theme-foundation',
    ]);

    artisanCommand('capell:install', [
        '--all-packages' => true,
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toBe([
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/welcome-tour',
            'vendor/composer-installed-plugin',
        ]);
});

it('fails before installing when selected packages have unavailable requirements', function (): void {
    setupInstallTest(['packageA', 'packageB']);
    CapellCore::getPackage('packageB')->requirements = ['packageC'];
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'packageB',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsOutputToContain('Selected packages have missing requirements: packageB requires packageC.')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('includes registered package requirements before selected packages', function (): void {
    setupInstallTest(['packageA', 'packageB']);
    CapellCore::getPackage('packageB')->requirements = ['packageA'];
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'packageB',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toBe(['packageA', 'packageB']);
});

it('allows selected packages when their requirements are also selected', function (): void {
    setupInstallTest(['packageA', 'packageB']);
    CapellCore::getPackage('packageB')->requirements = ['packageA'];
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'packageA,packageB',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->packages)->toBe(['packageA', 'packageB']);
});

it('prompts for the first user when the users table does not exist yet', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('Name', 'New User')
        ->expectsQuestion('Email', 'new@example.test')
        ->expectsQuestion('Password', 'password')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('New User')
        ->and($fake->capturedInput->newUser?->email)->toBe('new@example.test')
        ->and($fake->capturedInput->userId)->toBeNull();
});

it('creates the first user from cli options without prompting', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--name' => 'CI Admin',
        '--email' => 'ci@example.test',
        '--password' => 'password123',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('CI Admin')
        ->and($fake->capturedInput->newUser?->email)->toBe('ci@example.test')
        ->and($fake->capturedInput->newUser?->password)->toBe('password123')
        ->and($fake->capturedInput->userId)->toBeNull();
});

it('creates the first user from installer admin defaults without prompting', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    config()->set('capell-installer.admin_user', [
        'name' => 'Configured Admin',
        'email' => 'configured-admin@example.test',
        'password' => 'password123',
    ]);
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--fresh' => true,
        '--demo' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Configured Admin')
        ->and($fake->capturedInput->newUser?->email)->toBe('configured-admin@example.test')
        ->and($fake->capturedInput->newUser?->password)->toBe('password123')
        ->and($fake->capturedInput->demoContent)->toBeTrue()
        ->and($fake->capturedInput->freshInstall)->toBeTrue()
        ->and($fake->capturedInput->userId)->toBeNull();
});

it('creates the first user from core setup admin defaults when installer config is unavailable', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    config()->set('capell-installer.admin_user');
    config()->set('capell.install.admin_user', [
        'name' => 'Setup Admin',
        'email' => 'setup-admin@example.test',
        'password' => 'password123',
    ]);
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--fresh' => true,
        '--demo' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Setup Admin')
        ->and($fake->capturedInput->newUser?->email)->toBe('setup-admin@example.test')
        ->and($fake->capturedInput->newUser?->password)->toBe('password123')
        ->and($fake->capturedInput->userId)->toBeNull();
});

it('adds example role users from cli options', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--name' => 'CI Admin',
        '--email' => 'ci@example.test',
        '--password' => 'password123',
        '--role-users' => true,
        '--role-user-password' => 'password123',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->additionalUsers)->toHaveCount(2)
        ->and($fake->capturedInput->additionalUsers[0]->email)->toBe('super-admin@example.test')
        ->and($fake->capturedInput->additionalUsers[0]->roleName)->toBe('super_admin')
        ->and($fake->capturedInput->additionalUsers[1]->email)->toBe('editor@example.test')
        ->and($fake->capturedInput->additionalUsers[1]->roleName)->toBe('editor');
});

it('requires a password when creating role users non-interactively', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--name' => 'CI Admin',
        '--email' => 'ci@example.test',
        '--password' => 'password123',
        '--role-users' => true,
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])
        ->expectsOutput('Pass --role-user-password=<password> when using --role-users non-interactively.')
        ->assertExitCode(Command::FAILURE);
});

it('names the admin details and the role-user password together when both are missing', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();

    expect(fn () => artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--role-users' => true,
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])->run())->toThrow(
        NonInteractiveInputRequiredException::class,
        'Admin user is required in non-interactive mode. Pass --name=<name>, --email=<email>, and --password=<password>. Also: Pass --role-user-password=<password> when using --role-users.',
    );
});

it('keeps the original missing-input failure when another requirement is added', function (): void {
    $original = new NonInteractiveInputRequiredException('Admin user', 'Pass --user=<email>.');

    $combined = $original->withAlsoRequired('Pass --role-user-password=<password>.');

    expect($combined->getMessage())->toBe('Admin user is required in non-interactive mode. Pass --user=<email>. Also: Pass --role-user-password=<password>.')
        ->and($combined->getPrevious())->toBe($original);
});

it('allows creating a new admin user when users already exist', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsChoice(
            'Which admin user should we use?',
            '__create_admin_user__',
            [
                'existing' => 'Use an existing user',
                '__create_admin_user__' => 'Create a new admin user',
            ],
        )
        ->doesntExpectOutput('The selected user does not exist.')
        ->doesntExpectOutput('Select an existing user or create a new admin user.')
        ->doesntExpectOutput('Search for an existing admin user')
        ->doesntExpectOutput('Who should be the initial admin user?')
        ->expectsQuestion('Name', 'Admin User')
        ->expectsQuestion('Email', 'admin@example.test')
        ->expectsQuestion('Password', 'password')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Admin User')
        ->and($fake->capturedInput->newUser?->email)->toBe('admin@example.test')
        ->and($fake->capturedInput->userId)->toBeNull();
});

it('forces creating a new admin user during a fresh install', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--fresh' => true,
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->doesntExpectOutput('Which admin user should we use?')
        ->doesntExpectOutput('Search for an existing admin user')
        ->expectsQuestion('Name', 'Fresh Admin')
        ->expectsQuestion('Email', 'fresh@example.test')
        ->expectsQuestion('Password', 'password')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Fresh Admin')
        ->and($fake->capturedInput->newUser?->email)->toBe('fresh@example.test')
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->freshInstall)->toBeTrue();
});

it('bypasses the fresh install confirmation when fresh is forced', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--fresh' => 'force',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--name' => 'Forced Fresh Admin',
        '--email' => 'forced-fresh@example.test',
        '--password' => 'password',
    ])
        ->doesntExpectOutput('Fresh install cancelled.')
        ->doesntExpectOutput('Warning: this will delete all your data. Are you sure?')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Forced Fresh Admin')
        ->and($fake->capturedInput->newUser?->email)->toBe('forced-fresh@example.test')
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->freshInstall)->toBeTrue();
});

it('stops immediately when explicit fresh install confirmation is rejected', function (): void {
    setupInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--fresh' => true,
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'no')
        ->expectsOutput('Fresh install cancelled.')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('explains how to force a fresh install when running non-interactively', function (): void {
    setupInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--fresh' => true,
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])
        ->expectsOutput('Fresh install requires confirmation. Use --fresh=force for non-interactive runs.')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('refuses destructive fresh installs in production mode before planning', function (): void {
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--production' => true,
        '--fresh' => true,
    ])
        ->expectsOutput('Refusing --fresh in --production mode (data-destructive). Drop --fresh or rerun without --production.')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('forces creating a new admin user when reinstall confirmation enables a fresh install', function (): void {
    setupInstallTest();
    createTestUser();
    Site::factory()->createOne();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Capell is already installed. Delete all tables and data, then reinstall?', 'yes')
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->doesntExpectOutput('Which admin user should we use?')
        ->doesntExpectOutput('Search for an existing admin user')
        ->expectsQuestion('Name', 'Reinstall Admin')
        ->expectsQuestion('Email', 'reinstall@example.test')
        ->expectsQuestion('Password', 'password')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Reinstall Admin')
        ->and($fake->capturedInput->newUser?->email)->toBe('reinstall@example.test')
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->freshInstall)->toBeTrue();
});

it('stops when reinstall confirmation enables a fresh install and destructive confirmation is rejected', function (): void {
    setupInstallTest();
    createTestUser();
    Site::factory()->createOne();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Capell is already installed. Delete all tables and data, then reinstall?', 'yes')
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'no')
        ->expectsOutput('Fresh install cancelled.')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('allows selecting an existing admin user from the search prompt', function (): void {
    setupInstallTest();
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsChoice(
            'Which admin user should we use?',
            'existing',
            [
                'existing' => 'Use an existing user',
                '__create_admin_user__' => 'Create a new admin user',
            ],
        )
        ->expectsSearch(
            'Search for an existing admin user',
            (string) $user->id,
            '',
            [
                $user->id => 'Test User <test@example.com>',
            ],
        )
        ->doesntExpectOutput('The selected user does not exist.')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->newUser)->toBeNull();
});

it('allows selecting an existing admin user from the search prompt after filtering by name', function (): void {
    setupInstallTest();
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsChoice(
            'Which admin user should we use?',
            'existing',
            [
                'existing' => 'Use an existing user',
                '__create_admin_user__' => 'Create a new admin user',
            ],
        )
        ->expectsSearch(
            'Search for an existing admin user',
            (string) $user->id,
            'Test',
            [
                $user->id => 'Test User <test@example.com>',
            ],
        )
        ->doesntExpectOutput('The selected user does not exist.')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->newUser)->toBeNull();
});

it('does not collect frontend asset paths during non-interactive installs', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    writeStockInstallTestFrontendAssets();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://example.test',
        '--name' => 'CI Admin',
        '--email' => 'ci-assets@example.test',
        '--password' => 'password123',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
        '--no-frontend-build' => true,
    ])->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->assets)->toBeNull();
});

it('preserves named home routes during frontend installs', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    writeNamedWelcomeInstallTestRoutes();
    writeStockInstallTestFrontendAssets();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://example.test',
        '--name' => 'CI Admin',
        '--email' => 'ci-home-route@example.test',
        '--password' => 'password123',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-interaction' => true,
        '--no-frontend-build' => true,
    ])->assertExitCode(Command::SUCCESS);

    $routesContent = file_get_contents(base_path('routes/web.php'));
    $pageControllerClassPattern = '\\\\?' . preg_quote(PageController::class, '/');

    expect($fake->callCount)->toBe(1)
        ->and($routesContent)->toMatch('/Route::get\s*\(\s*[\'"]\/[\'"]\s*,\s*' . $pageControllerClassPattern . '::class\s*\)\s*->name\s*\(\s*[\'"]home[\'"]\s*\)/');
});

it('does not prompt for frontend asset paths during interactive installs', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    writeStockInstallTestFrontendAssets();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://example.test',
        '--name' => 'CI Admin',
        '--email' => 'ci-assets@example.test',
        '--password' => 'password123',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Let Capell handle the homepage?', 'yes')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->assets)->toBeNull();
});

it('can run an npm build after installing a frontend package', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    $fake = bindFakeRunInstallAction();

    registerInstallTestFrontendCommand(0);

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://example.test',
        '--name' => 'CI Admin',
        '--email' => 'ci-build@example.test',
        '--password' => 'password123',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Let Capell handle the homepage?', 'yes')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'yes')
        ->expectsOutputToContain('Install frontend dependencies and build assets')
        ->expectsOutput('Production build completed successfully.')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1);
});

it('fails instead of reporting a completed install when the requested npm build fails', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    $fake = bindFakeRunInstallAction();

    registerInstallTestFrontendCommand(1);

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://example.test',
        '--name' => 'CI Admin',
        '--email' => 'ci-build-failure@example.test',
        '--password' => 'password123',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Let Capell handle the homepage?', 'yes')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsOutput('Frontend dependency installation or build failed.')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(1);
});

it('collects cache choices before confirming the installation', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
    ])
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsQuestion('Name', 'New User')
        ->expectsQuestion('Email', 'new@example.test')
        ->expectsQuestion('Password', 'password')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsQuestion('Which caches would you like to clear?', ['page', 'views'])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->cachesToClear)->toBe([]);
});

it('does not ask for cache selection after a fresh seeded install', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--fresh' => true,
        '--seed' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--name' => 'Fresh Admin',
        '--email' => 'fresh@example.test',
        '--password' => 'password123',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->freshInstall)->toBeTrue()
        ->and($fake->capturedInput->seedDatabase)->toBeTrue()
        ->and($fake->capturedInput->cachesToClear)->toBe([]);
});

it('refuses an unattended install outside local when APP_URL is empty', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    app()->detectEnvironment(fn (): string => 'production');
    config()->set('app.url', '');
    $fake = bindFakeRunInstallAction();

    expect(fn () => artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--no-interaction' => true,
    ])->run())->toThrow(NonInteractiveInputRequiredException::class, 'APP_URL');

    expect($fake->callCount)->toBe(0);
});

it('falls back to the php artisan serve address when APP_URL is empty in the local environment', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    app()->detectEnvironment(fn (): string => 'local');
    config()->set('app.url', '');
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--plan' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('http://localhost:8000')
        ->assertSuccessful();

    expect($fake->callCount)->toBe(0);
});

it('asks for package selection during interactive fresh demo installs', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'capell-app/demo-kit',
        'vendor/demo-package',
    ]);
    dropUsersTableForInstallTest();
    CapellCore::getPackage('capell-app/demo-kit')->demo = true;
    CapellCore::getPackage('vendor/demo-package')->demo = true;
    config()->set('app.url', 'https://demo.example.test');
    config()->set('capell.install.debug', true);
    Log::spy();

    $capturedInput = null;

    RunInstallAction::mock()
        ->shouldReceive('runWithResult')
        ->once()
        ->andReturnUsing(function (InstallInputData $inputData) use (&$capturedInput): InstallRunResultData {
            $capturedInput = $inputData;

            return BuildInstallRunResultAction::run($inputData);
        });

    ClearCachesAction::shouldRun()
        ->once()
        ->withArgs(fn (array $cachesToClear): bool => $cachesToClear === ['all']);

    artisanCommand('capell:install', [
        '--fresh' => true,
        '--demo' => true,
    ])
        ->expectsOutput('You are about to install Capell with a fresh database refresh and demo content.')
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->expectsQuestion("What is the site's address?", 'https://demo.example.test')
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'capell-app/demo-kit',
        ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->assertExitCode(Command::SUCCESS);

    $capturedInput = expectPresent($capturedInput);

    expect($capturedInput)->not()->toBeNull()
        ->and($capturedInput->freshInstall)->toBeTrue()
        ->and($capturedInput->demoContent)->toBeTrue()
        ->and($capturedInput->packages)->toContain(
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/demo-kit',
        )
        ->and($capturedInput->packages)->not->toContain('vendor/demo-package');
});

it('can orchestrate the fresh demo shortcut for every package without post-install prompts', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'capell-app/welcome-tour',
        'capell-app/content-sections',
        'capell-app/demo-kit',
        'vendor/demo-package',
    ]);
    dropUsersTableForInstallTest();
    CapellCore::getPackage('capell-app/demo-kit')->demo = true;
    CapellCore::getPackage('vendor/demo-package')->demo = true;
    config()->set('app.url', 'https://demo.example.test');
    config()->set('capell.install.debug', true);
    Log::spy();
    $capturedInput = null;

    RunInstallAction::mock()
        ->shouldReceive('runWithResult')
        ->once()
        ->andReturnUsing(function (InstallInputData $inputData) use (&$capturedInput): InstallRunResultData {
            $capturedInput = $inputData;

            return BuildInstallRunResultAction::run($inputData);
        });

    ClearCachesAction::shouldRun()
        ->once()
        ->withArgs(fn (array $cachesToClear): bool => $cachesToClear === ['all']);
    bindInstallCommandPreflightProcessFactory(packages: [
        'capell-app/marketplace',
        'capell-app/theme-foundation',
    ]);

    artisanCommand('capell:install', [
        '--fresh' => true,
        '--demo' => true,
        '--package-mode' => 'all',
    ])
        ->expectsOutput('You are about to install Capell with a fresh database refresh and demo content.')
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->expectsQuestion("What is the site's address?", 'https://demo.example.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->assertExitCode(Command::SUCCESS);

    $capturedInput = expectPresent($capturedInput);
    $newUser = expectPresent($capturedInput->newUser);

    expect($capturedInput)->not()->toBeNull()
        ->and($capturedInput->freshInstall)->toBeTrue()
        ->and($capturedInput->seedDatabase)->toBeFalse()
        ->and($capturedInput->demoContent)->toBeTrue()
        ->and($capturedInput->siteUrl)->toBe('https://demo.example.test')
        ->and($capturedInput->newUser)->not()->toBeNull()
        ->and($newUser->name)->toBe('Capell Admin')
        ->and($newUser->email)->toBe('admin@example.test')
        ->and($capturedInput->selectedThemeKey)->toBe('default')
        ->and($capturedInput->installDeveloperTooling)->toBeFalse()
        ->and($capturedInput->packages)->toContain(
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/welcome-tour',
            'capell-app/content-sections',
            'capell-app/demo-kit',
            'vendor/demo-package',
        )
        ->and($capturedInput->cachesToClear)->toBe([]);

    Log::getFacadeRoot()->shouldHaveReceived('debug')
        ->with('capell.install: starting command', Mockery::type('array'))
        ->once();
    Log::getFacadeRoot()->shouldHaveReceived('debug')
        ->with('capell.install: resolved site url', Mockery::on(
            fn (array $context): bool => $context['site_url'] === 'https://demo.example.test',
        ))
        ->once();
    Log::getFacadeRoot()->shouldHaveReceived('debug')
        ->with('capell.install: using default fresh demo admin user', Mockery::on(
            fn (array $context): bool => $context['email'] === 'admin@example.test',
        ))
        ->once();
    Log::getFacadeRoot()->shouldHaveReceived('debug')
        ->with('capell.install: running install orchestration', Mockery::type('array'))
        ->once();
    Log::getFacadeRoot()->shouldHaveReceived('debug')
        ->with('capell.install: finished command', Mockery::type('array'))
        ->once();
});

it('passes sitemap option to InstallInputData when requested', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--generate-sitemap' => true,
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->generateSitemap)->toBeTrue()
        ->and($fake->capturedInput->generateStaticSite)->toBeFalse();
});

it('passes developer tooling options to InstallInputData when requested', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--developer-tooling' => true,
    ])
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->installDeveloperTooling)->toBeTrue()
        ->and($fake->capturedInput->configureBoostDeveloperTooling)->toBeTrue();
});

it('can install developer tooling without running boost install', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--developer-tooling' => true,
        '--no-boost-install' => true,
    ])
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->installDeveloperTooling)->toBeTrue()
        ->and($fake->capturedInput->configureBoostDeveloperTooling)->toBeFalse();
});

it('does not rerun boost install when developer tooling is already installed', function (): void {
    setupInstallTest();
    bindDeveloperToolingInstallationState(true);
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->installDeveloperTooling)->toBeTrue()
        ->and($fake->capturedInput->configureBoostDeveloperTooling)->toBeFalse();
});

it('defaults interactive developer tooling to disabled', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
    ])
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsQuestion('Name', 'New User')
        ->expectsQuestion('Email', 'new@example.test')
        ->expectsQuestion('Password', 'password')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsQuestion('Which caches would you like to clear?', ['page', 'views'])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->installDeveloperTooling)->toBeFalse()
        ->and($fake->capturedInput->configureBoostDeveloperTooling)->toBeFalse();
});

it('defaults interactive cache clearing to every specific cache option', function (): void {
    expect(InstallCacheOptionCatalog::defaultKeys())->toBe([
        'page',
        'config',
        'views',
        'admin',
        'components',
        'widgets',
        'configurators',
        'filament-components',
    ])->not()->toContain('all');
});

it('installs a one-site, one-language demo when --demo is given', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--demo' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->demoContent)->toBeTrue()
        ->and($fake->capturedInput->seedDefaultData)->toBeTrue()
        ->and($fake->capturedInput->demoLanguages)->toBe(['en'])
        ->and($fake->capturedInput->demoSites)->toBe([config('app.name', 'Capell Application')]);
});

it('builds the demo in the application language alone', function (): void {
    setupInstallTest();
    config()->set('app.locale', 'de');
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--demo' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->languages)->toBe(['de'])
        ->and($fake->capturedInput->demoLanguages)->toBe(['de']);
});

it('does not install demo content when --demo is omitted', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->demoContent)->toBeFalse()
        ->and($fake->capturedInput->demoLanguages)->toBeNull()
        ->and($fake->capturedInput->demoSites)->toBeNull();
});

it('includes available demo packages when demo content is requested', function (): void {
    setupInstallTest([
        'capell-app/core',
        'capell-app/admin',
        'capell-app/frontend',
        'vendor/demo-package',
    ]);
    CapellCore::getPackage('vendor/demo-package')->demo = true;
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--demo' => true,
        '--packages' => 'capell-app/core,capell-app/admin,capell-app/frontend',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->demoContent)->toBeTrue()
        ->and($fake->capturedInput->packages)->toContain('vendor/demo-package');
});

it('seeds default data by default from the console install command', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->seedDefaultData)->toBeTrue();
});

it('allows default data to be skipped from the console install command', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--no-seed-default-data' => true,
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->seedDefaultData)->toBeFalse();
});

it('runs the application database seeder when requested from the console install command', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
        '--seed' => true,
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->seedDefaultData)->toBeTrue()
        ->and($fake->capturedInput->seedDatabase)->toBeTrue();
});

it('does not run the application database seeder by default from the console install command', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->seedDatabase)->toBeFalse();
});

it('passes freshInstall=true to InstallInputData when --fresh and --demo are given', function (): void {
    setupInstallTest();
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--fresh' => true,
        '--demo' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Warning: this will delete all your data. Are you sure?', 'yes')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->userId)->toBe($user->id)
        ->and($fake->capturedInput->demoContent)->toBeTrue()
        ->and($fake->capturedInput->demoLanguages)->toBe(['en'])
        ->and($fake->capturedInput->demoSites)->toBe([config('app.name', 'Capell Application')])
        ->and($fake->capturedInput->freshInstall)->toBeTrue();
});

it('returns FAILURE when no packages are selected', function (): void {
    Storage::fake();
    $fakeFileManager = new FakeMigrationFilesystem;
    app()->instance(MigrationFilesystemInterface::class, $fakeFileManager);

    $fake = bindFakeRunInstallAction();

    // No packages registered, so getSelectedPackages() returns empty
    artisanCommand('capell:install', [
        '--packages' => 'nonexistent-package',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('passes multiple packages to InstallInputData', function (): void {
    setupInstallTest(['test1', 'test2']);
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test1,test2',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Build production frontend assets now?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->packages)->toContain('test1', 'test2');
});

it('passes explicit selected theme key into InstallInputData', function (): void {
    setupInstallTest(['capell-app/theme-corporate']);
    CapellCore::getPackage('capell-app/theme-corporate')->type = PackageTypeEnum::Theme;
    CapellCore::getPackage('capell-app/theme-corporate')->themeKey = 'corporate';
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/theme-corporate',
        '--theme' => 'corporate',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->selectedThemeKey)->toBe('corporate');
});

it('lets interactive installs choose no starter theme', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
    ])
        ->expectsQuestion('Which starter theme should be installed?', 'none')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->selectedThemeKey)->toBeNull();
});

it('uses install profile defaults when explicit install options are omitted', function (): void {
    setupInstallTest(['test', 'app/equidynamics-theme']);
    CapellCore::getPackage('app/equidynamics-theme')->type = PackageTypeEnum::Theme;
    CapellCore::getPackage('app/equidynamics-theme')->themeKey = 'equidynamics';
    config([
        'capell.install_profiles' => [
            'equidynamics' => [
                'packages' => ['test'],
                'theme' => 'equidynamics',
                'demo' => true,
                'languages' => ['en'],
                'sites' => ['Equidynamics'],
            ],
        ],
    ]);

    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--profile' => 'equidynamics',
        '--url' => 'https://equidynamics.test',
        '--user' => 'test@example.com',
        '--clear-cache' => true,
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->packages)->toContain('test', 'app/equidynamics-theme')
        ->and($fake->capturedInput->selectedThemeKey)->toBe('equidynamics')
        ->and($fake->capturedInput->demoContent)->toBeTrue()
        ->and($fake->capturedInput->demoLanguages)->toBe(['en'])
        ->and($fake->capturedInput->demoSites)->toBe(['Equidynamics']);
});

it('refuses the production fresh demo shortcut before executing installation', function (): void {
    app()->instance('env', 'production');
    $spy = RunInstallAction::spy();
    artisanCommand('capell:install', ['--fresh' => 'force', '--demo' => true, '--no-interaction' => true])
        ->expectsOutputToContain(__('capell-core::install.demo.production_credentials_refused'))
        ->assertExitCode(Command::FAILURE);
    $spy->shouldNotHaveReceived('handle');
});

it('leaves application files and install actions untouched when the final review is declined', function (): void {
    setupInstallTest(['capell-app/admin', 'capell-app/frontend', 'capell-app/installer']);
    CapellCore::getPackage('capell-app/frontend')->scopes = [PackageScopeEnum::Frontend];
    unlink(base_path('app/Providers/Filament/AdminPanelProvider.php'));
    $fake = bindFakeRunInstallAction();
    $routesPath = tempnam(sys_get_temp_dir(), 'install-review-routes-');
    $envPath = tempnam(sys_get_temp_dir(), 'install-review-env-');
    file_put_contents($routesPath, "<?php\nRoute::get('/', fn () => view('welcome'));\n");
    file_put_contents($envPath, "APP_NAME=Example\n");
    config(['capell.install.welcome_routes_web_path' => $routesPath, 'capell.install.welcome_env_path' => $envPath]);
    $routesBefore = file_get_contents($routesPath);
    $envBefore = file_get_contents($envPath);
    $modelBefore = file_get_contents(base_path('app/Models/User.php'));
    $composerBefore = file_get_contents(base_path('composer.json'));
    try {
        artisanCommand('capell:install', [
            '--packages' => 'capell-app/admin,capell-app/frontend',
            '--url' => 'https://example.test',
            '--name' => 'Review Admin', '--email' => 'review@example.test', '--password' => 'private-review-password',
            '--theme' => 'none', '--clear-cache' => true,
        ])
            ->expectsConfirmation('Create the required Filament admin panel during installation?', 'yes')
            ->expectsConfirmation('Let Capell handle the homepage?', 'yes')
            ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
            ->expectsConfirmation('Build production frontend assets now?', 'no')
            ->expectsConfirmation('Remove the browser installer package after a successful install?', 'no')
            ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
            ->expectsOutputToContain('Review your installation')
            ->expectsOutputToContain('Create and register a Filament admin panel')
            ->expectsConfirmation('Install Capell with these settings?', 'no')
            ->expectsOutput('Installation cancelled. No installation changes were applied.')
            ->assertExitCode(Command::SUCCESS);
        expect($fake->callCount)->toBe(0)
            ->and(file_get_contents($routesPath))->toBe($routesBefore)
            ->and(file_get_contents($envPath))->toBe($envBefore)
            ->and(file_get_contents(base_path('app/Models/User.php')))->toBe($modelBefore)
            ->and(file_get_contents(base_path('composer.json')))->toBe($composerBefore)
            ->and(is_file(base_path('app/Providers/Filament/AdminPanelProvider.php')))->toBeFalse();
    } finally {
        unlink($routesPath);
        unlink($envPath);
    }
});

function bindInstallCommandFrontendBuild(int $exitCode = 0): object
{
    markInstallTestPackageAsFrontend('capell-app/frontend');
    $build = new class
    {
        public int $calls = 0;
    };
    $kernel = resolve(Kernel::class);
    $artisan = new ReflectionMethod($kernel, 'getArtisan')->invoke($kernel);
    $artisan->add(new ClosureCommand('capell:frontend-after-install {--apply}', function () use ($build, $exitCode): int {
        $build->calls++;

        return $exitCode;
    }));

    return $build;
}

/**
 * The sign-in link is issued by a new artisan process, because on a fresh application
 * Admin's command only exists once this install has added Admin.
 */
function bindInstallCommandSignInLink(int $exitCode = 0): object
{
    $issued = new class
    {
        /** @var list<string> */
        public array $emails = [];

        /** @var list<string|false|null> */
        public array $appUrls = [];
    };

    app()->instance(ArtisanSubprocessRunner::class, new ArtisanSubprocessRunner(new readonly class($issued, $exitCode) implements ProcessFactoryInterface
    {
        public function __construct(private object $issued, private int $exitCode) {}

        public function make(array|string $command, ?string $cwd = null, ?array $environment = null): FakeProcess
        {
            $argv = is_array($command) ? array_values($command) : [$command];
            $position = array_search('capell:admin-login-link', $argv, true);

            if ($position === false) {
                return new FakeProcess($argv, 0, '');
            }

            $this->issued->emails[] = (string) ($argv[$position + 1] ?? '');
            $this->issued->appUrls[] = $environment['APP_URL'] ?? null;

            return new FakeProcess($argv, $this->exitCode, "Sign-in link created. It works once and expires in 15 minutes.\nhttps://hartley.test/admin/sign-in-link?user=1&signature=one-time\n");
        }
    }));

    return $issued;
}

/** Admin installed by an earlier run: its sign-in link command is already registered in this process. */
function registerInstalledAdminSignInLinkCommand(): void
{
    $kernel = resolve(Kernel::class);
    $artisan = new ReflectionMethod($kernel, 'getArtisan')->invoke($kernel);
    $artisan->add(new ClosureCommand('capell:admin-login-link {email}', static fn (): int => 0));
}

it('asks only the site type, site name and email on the default path, then ends with the site and a sign-in link', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace'], foundationThemeAvailable: true);
    CapellCore::getPackage('capell-app/marketplace')->requirements = ['capell-app/admin', 'capell-app/core'];
    configureInstallSuiteForTest(demo: true);
    config()->set('app.url', 'https://hartley.test');
    $fake = bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $signIn = bindInstallCommandSignInLink();

    artisanCommand('capell:install')
        ->expectsQuestion('What are you building?', 'site')
        ->expectsQuestion('What is the site called?', 'Hartley Dental')
        ->expectsQuestion('Email', 'ben.hartley@example.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->doesntExpectOutputToContain("What is the site's address?")
        ->doesntExpectOutputToContain('Start with sample content')
        ->expectsOutputToContain('https://hartley.test/admin/sign-in-link?user=1&signature=one-time')
        ->assertSuccessful();

    expect($fake->callCount)->toBe(1)
        ->and($build->calls)->toBe(1)
        ->and($signIn->emails)->toBe(['ben.hartley@example.test'])
        ->and($fake->capturedInput->siteName)->toBe('Hartley Dental')
        ->and($fake->capturedInput->siteUrl)->toBe('https://hartley.test')
        ->and($fake->capturedInput->demoContent)->toBeTrue()
        ->and($fake->capturedInput->demoSites)->toBe(['Hartley Dental'])
        ->and($fake->capturedInput->demoLanguages)->toBe([config('app.locale', 'en')])
        ->and($fake->capturedInput->newUser?->email)->toBe('ben.hartley@example.test')
        ->and($fake->capturedInput->newUser?->name)->toBe('Ben Hartley')
        ->and(mb_strlen((string) $fake->capturedInput->newUser?->password))->toBeGreaterThanOrEqual(32)
        ->and($fake->capturedInput->packages)->toContain('capell-app/admin', 'capell-app/frontend')
        ->and($fake->capturedInput->extraPackages)->toContain('capell-app/form-builder')
        ->and($fake->capturedInput->extraPackages)->not->toContain('capell-app/newsletter')
        ->and($fake->capturedInput->installDeveloperTooling)->toBeFalse()
        ->and($fake->capturedInput->installWelcomeRoute)->toBeFalse();
});

it('asks only for the email on a fresh application where this run adds Admin, and issues the link afterwards', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    configureInstallSuiteForTest(demo: true);
    config()->set('app.url', 'https://hartley.test');
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $signIn = bindInstallCommandSignInLink();

    expect(Artisan::all())->not->toHaveKey('capell:admin-login-link');

    artisanCommand('capell:install', ['--site-name' => 'Hartley Dental'])
        ->expectsQuestion('What are you building?', 'site')
        ->expectsQuestion('Email', 'ben@example.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsOutputToContain('https://hartley.test/admin/sign-in-link?user=1&signature=one-time')
        ->assertSuccessful();

    expect($signIn->emails)->toBe(['ben@example.test'])
        ->and($fake->capturedInput->newUser?->email)->toBe('ben@example.test');
});

it('accepts --email alone on a fresh application where this run adds Admin', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $signIn = bindInstallCommandSignInLink();

    artisanCommand('capell:install', ['--packages' => 'capell-app/admin,capell-app/frontend', '--email' => 'ben@example.test', '--url' => 'https://hartley.test', '--no-interaction' => true])
        ->expectsOutputToContain('https://hartley.test/admin/sign-in-link?user=1&signature=one-time')
        ->assertSuccessful();

    expect($signIn->emails)->toBe(['ben@example.test'])
        ->and($fake->capturedInput->newUser?->name)->toBe('Ben')
        ->and(mb_strlen((string) $fake->capturedInput->newUser?->password))->toBeGreaterThanOrEqual(32);
});

it('starts an unattended --email install from the default site type so this run adds Admin and ends with a link', function (): void {
    setupInstallTest(['capell-app/core'], foundationThemeAvailable: true);
    configureInstallSuiteForTest(demo: true);
    config(['capell.install.recommendations' => ['marketing' => config('capell.install.recommendations.site')]]);
    $fake = bindFakeRunInstallAction();
    $signIn = bindInstallCommandSignInLink();

    artisanCommand('capell:install', ['--email' => 'ben@example.test', '--url' => 'https://hartley.test', '--no-frontend-build' => true, '--no-interaction' => true])
        ->expectsOutputToContain('https://hartley.test/admin/sign-in-link?user=1&signature=one-time')
        ->assertSuccessful();

    expect([...$fake->capturedInput->packages, ...$fake->capturedInput->extraPackages])->toContain('capell-app/admin')
        ->and($signIn->emails)->toBe(['ben@example.test']);
});

it('uses the php artisan serve address and writes it to APP_URL when the application keeps the stock APP_URL', function (string $stockUrl): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    app()->instance('env', 'local');
    config()->set('app.url', $stockUrl);
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $signIn = bindInstallCommandSignInLink();
    $envPath = base_path('.env');
    $envBefore = is_file($envPath) ? file_get_contents($envPath) : null;
    $backups = glob($envPath . '.*') ?: [];
    file_put_contents($envPath, "APP_NAME=Hartley\nAPP_URL={$stockUrl}\n");

    try {
        artisanCommand('capell:install', ['--packages' => 'capell-app/admin,capell-app/frontend', '--email' => 'ben@example.test', '--no-interaction' => true])
            ->assertSuccessful();

        expect($fake->capturedInput->siteUrl)->toBe('http://localhost:8000')
            ->and($signIn->appUrls)->toBe(['http://localhost:8000'])
            ->and(config('app.url'))->toBe('http://localhost:8000')
            ->and(file_get_contents($envPath))->toContain('APP_URL=http://localhost:8000');
    } finally {
        $envBefore === null ? @unlink($envPath) : file_put_contents($envPath, $envBefore);
        foreach (array_diff(glob($envPath . '.*') ?: [], $backups) as $backup) {
            @unlink($backup);
        }
    }
})->with(['stock' => 'http://localhost', 'stock with slash' => 'http://localhost/', 'empty' => '']);

it('says sample content was seeded only when this run added pages', function (bool $addsPage): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    bindInstallCommandSignInLink();
    Page::factory()->create();
    app()->instance(ResolveInstallFirstPageStatusAction::class, new class
    {
        public function handle(): string
        {
            return 'present_unverified';
        }
    });
    $fake = bindFakeRunInstallAction();
    $fake->result = new InstallRunResultData(
        selectedPackages: ['capell-app/core'],
        completedSteps: [InstallPlan::STEP_RUN_MIGRATIONS_POST, InstallPlan::STEP_MARK_CORE_INSTALLED],
        doctorStatus: 'passed',
    );

    if ($addsPage) {
        $fake->during = static fn () => Page::factory()->create();
    }

    $command = artisanCommand('capell:install', ['--packages' => 'capell-app/admin,capell-app/frontend', '--demo' => true, '--email' => 'ben@example.test', '--url' => 'https://hartley.test', '--no-frontend-build' => true, '--no-interaction' => true]);

    $addsPage
        ? $command->expectsOutputToContain('Demo content is seeded')
        : $command->doesntExpectOutputToContain('Demo content is seeded')->expectsOutputToContain('Your homepage is published at https://hartley.test');

    $command->assertSuccessful();
})->with(['nothing added' => false, 'a page added' => true]);

it('keeps http://localhost for a stock APP_URL when the application runs under Sail', function (string $stockUrl): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    app()->instance('env', 'local');
    config()->set('app.url', $stockUrl);
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $signIn = bindInstallCommandSignInLink();
    $envPath = base_path('.env');
    $envBefore = is_file($envPath) ? file_get_contents($envPath) : null;
    $backups = glob($envPath . '.*') ?: [];
    file_put_contents($envPath, "APP_NAME=Hartley\nAPP_URL={$stockUrl}\n");
    $_SERVER['LARAVEL_SAIL'] = '1';

    try {
        artisanCommand('capell:install', ['--packages' => 'capell-app/admin,capell-app/frontend', '--email' => 'ben@example.test', '--no-interaction' => true])
            ->assertSuccessful();

        expect($fake->capturedInput->siteUrl)->toBe('http://localhost')
            ->and(rtrim((string) $signIn->appUrls[0], '/'))->toBe('http://localhost')
            ->and(file_get_contents($envPath))->not->toContain(':8000');
    } finally {
        unset($_SERVER['LARAVEL_SAIL']);
        $envBefore === null ? @unlink($envPath) : file_put_contents($envPath, $envBefore);
        foreach (array_diff(glob($envPath . '.*') ?: [], $backups) as $backup) {
            @unlink($backup);
        }
    }
})->with(['stock' => 'http://localhost', 'empty' => '']);

it('asks for the site address only when APP_URL is not a usable address', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    configureInstallSuiteForTest();
    config()->set('app.url', 'not a url');
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', ['--user' => $existing->email, '--site-name' => 'Hartley Dental'])
        ->expectsQuestion('What are you building?', 'site')
        ->expectsQuestion("What is the site's address?", 'https://hartley.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->assertSuccessful();

    expect($fake->capturedInput->siteUrl)->toBe('https://hartley.test');
});

it('still ends with a sign-in link after the reviewed settings are edited', function (): void {
    setupInstallTest(['capell-app/core'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    $signIn = bindInstallCommandSignInLink();
    registerInstalledAdminSignInLinkCommand();
    $reviewChoices = ['install' => 'Install with these settings', 'site' => 'Change the site address', 'packages' => 'Choose packages and theme', 'administrator' => 'Change the administrator', 'customise' => 'Customise settings', 'app-url' => 'Change whether APP_URL is updated', 'profile' => 'Save these settings as a reusable profile', 'cancel' => 'Cancel'];

    artisanCommand('capell:install', [
        '--customise' => true,
        '--packages' => 'capell-app/core',
        '--url' => 'https://hartley.test',
        '--email' => 'ben.hartley@example.test',
        '--site-name' => 'Hartley Dental',
        '--no-seed-default-data' => true,
        '--theme' => 'foundation',
        '--clear-cache' => true,
    ])
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsChoice('Review or change your settings', 'site', $reviewChoices)
        ->expectsQuestion("What is the site's address?", 'https://hartley.test')
        ->expectsChoice('Review or change your settings', 'install', $reviewChoices)
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->expectsOutputToContain('https://hartley.test/admin/sign-in-link?user=1&signature=one-time')
        ->assertSuccessful();

    expect($signIn->emails)->toBe(['ben.hartley@example.test'])
        ->and($fake->capturedInput->newUser?->email)->toBe('ben.hartley@example.test');
});

it('still asks for a password when this install adds no Admin to issue a sign-in link', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    configureInstallSuiteForTest(demo: false);
    config()->set('capell.install.recommendations.site.packages', ['capell-app/frontend']);
    config()->set('app.url', 'https://hartley.test');

    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();

    artisanCommand('capell:install', ['--site-name' => 'Hartley Dental'])
        ->expectsQuestion('What are you building?', 'site')
        ->expectsQuestion('Email', 'ben@example.test')
        ->expectsQuestion('Password', 'a-long-private-password')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->assertSuccessful();

    expect($fake->capturedInput->newUser?->password)->toBe('a-long-private-password')
        ->and($fake->capturedInput->demoContent)->toBeFalse();
});

it('installs nothing when the single confirmation is declined', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    configureInstallSuiteForTest();
    $fake = bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', ['--url' => 'https://hartley.test', '--user' => $existing->email, '--site-name' => 'Hartley Dental'])
        ->expectsQuestion('What are you building?', 'site')
        ->expectsConfirmation('Install Capell with these settings?', 'no')
        ->expectsOutput('Installation cancelled. No installation changes were applied.')
        ->assertSuccessful();

    expect($fake->callCount)->toBe(0)
        ->and($build->calls)->toBe(0);
});

it('lists about eight everyday options in help and marks the rest advanced or deprecated', function (): void {
    $options = resolve(Kernel::class)->all()['capell:install']->getDefinition()->getOptions();
    $everyday = array_keys(array_filter(
        $options,
        static fn (InputOption $option): bool => ! str_starts_with($option->getDescription(), 'Advanced:') && ! str_starts_with($option->getDescription(), 'Deprecated:'),
    ));

    expect($everyday)->toEqualCanonicalizing(['preset', 'site-name', 'email', 'demo', 'packages', 'plan', 'customise', 'fresh'])
        ->and(array_slice(array_keys($options), 0, count($everyday)))->toEqualCanonicalizing($everyday);
});

it('keeps a deprecated selection option working and names its replacement', function (string $option, mixed $value, string $replacement): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', [$option => $value, '--url' => 'https://hartley.test', '--user' => $existing->email, '--no-interaction' => true])
        ->expectsOutputToContain($option . ' is deprecated. Use ' . $replacement . ' instead.')
        ->assertSuccessful();

    expect($fake->callCount)->toBe(1);
})->with([
    'all packages' => ['--all-packages', true, '--packages'],
    'package mode' => ['--package-mode', 'all', '--packages'],
    'minimal' => ['--minimal', true, '--packages=capell-app/admin,capell-app/frontend'],
]);

it('installs only Core, Admin, Frontend and the default theme with --minimal and asks just the site questions', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace'], foundationThemeAvailable: true);
    configureInstallSuiteForTest(demo: true);
    $fake = bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    config()->set('app.url', 'https://hartley.test');

    artisanCommand('capell:install', ['--minimal' => true, '--user' => $existing->email])
        ->expectsQuestion('What is the site called?', 'Hartley Dental')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->doesntExpectOutputToContain('What are you building?')
        ->doesntExpectOutputToContain('sample content')
        ->assertSuccessful();

    expect($fake->capturedInput->packages)->toEqualCanonicalizing(['capell-app/admin', 'capell-app/frontend', 'capell-app/theme-foundation'])
        ->and($fake->capturedInput->extraPackages)->toBe([])
        ->and($fake->capturedInput->demoContent)->toBeFalse()
        ->and($fake->capturedInput->selectedThemeKey)->toBe(ThemePackageCandidates::FOUNDATION_KEY)
        ->and($fake->capturedInput->installWelcomeRoute)->toBeFalse()
        ->and($fake->capturedInput->installDeveloperTooling)->toBeFalse()
        ->and($fake->capturedInput->siteName)->toBe('Hartley Dental')
        ->and($fake->capturedInput->guidedSetupTrack)->toBe(GuidedSetupTrack::Developer)
        ->and($build->calls)->toBe(1);
});

it('completes --minimal without a single question when every answer is supplied', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', [
        '--minimal' => true,
        '--url' => 'https://hartley.test',
        '--user' => $existing->email,
        '--site-name' => 'Hartley Dental',
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect($fake->capturedInput->packages)->toEqualCanonicalizing(['capell-app/admin', 'capell-app/frontend', 'capell-app/theme-foundation'])
        ->and($fake->capturedInput->siteName)->toBe('Hartley Dental')
        ->and($fake->capturedInput->demoContent)->toBeFalse()
        ->and($build->calls)->toBe(1);
});

it('skips the frontend build when --no-frontend-build is passed and leaves the build tip in the handoff', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $existing = createTestUser();
    $handoffPath = sys_get_temp_dir() . '/capell-installer-handoff-' . bin2hex(random_bytes(6)) . '.json';

    try {
        artisanCommand('capell:install', [
            '--minimal' => true,
            '--url' => 'https://hartley.test',
            '--user' => $existing->email,
            '--no-frontend-build' => true,
            '--handoff-json' => $handoffPath,
            '--no-interaction' => true,
        ])->assertSuccessful();

        $handoff = json_decode((string) file_get_contents($handoffPath), true, flags: JSON_THROW_ON_ERROR);
        expect($build->calls)->toBe(0)
            ->and(collect($handoff['tips'])->pluck('key')->contains('frontend_build'))->toBeTrue();
    } finally {
        if (is_file($handoffPath)) {
            unlink($handoffPath);
        }
    }
});

it('keeps --minimal free of tooling, homepage and installer prompts when another option leaves the default flow', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', ['--minimal' => true, '--seed' => true, '--url' => 'https://hartley.test', '--user' => $existing->email, '--site-name' => 'Hartley Dental'])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->assertSuccessful();

    expect($fake->capturedInput->installDeveloperTooling)->toBeFalse()
        ->and($fake->capturedInput->installWelcomeRoute)->toBeFalse();
});

it('does not build the frontend when --no-frontend-build overrides --build-assets', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', ['--minimal' => true, '--build-assets' => true, '--no-frontend-build' => true, '--url' => 'https://hartley.test', '--user' => $existing->email, '--no-interaction' => true])
        ->assertSuccessful();

    expect($build->calls)->toBe(0);
});

it('refuses --minimal combined with options that choose packages, content or tooling', function (string $option, mixed $value): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', ['--minimal' => true, $option => $value, '--no-interaction' => true])
        ->expectsOutputToContain($option)
        ->assertFailed();

    expect($fake->callCount)->toBe(0);
})->with([
    'packages' => ['--packages', 'capell-app/admin'],
    'all packages' => ['--all-packages', true],
    'demo' => ['--demo', true],
    'customise' => ['--customise', true],
    'developer tooling' => ['--developer-tooling', true],
]);

function configureInstallPresetsForTest(): void
{
    config(['capell.install.recommendations' => [
        'site' => [
            'label' => 'Test site',
            'description' => 'A site for testing.',
            'packages' => ['capell-app/admin', 'capell-app/frontend'],
            'recommended' => ['capell-app/form-builder' => 'Forms with an inbox.'],
            'optional' => ['capell-app/newsletter' => 'Collect subscribers.'],
            'theme' => 'default',
            'demo' => false,
            'order' => 10,
        ],
        'lean' => [
            'label' => 'Lean admin',
            'description' => 'Only the admin workspace.',
            'packages' => ['capell-app/admin'],
            'theme' => 'default',
            'demo' => true,
            'order' => 20,
        ],
    ]]);

    GetPluginsAction::mock()->shouldReceive('handle')->andReturn(collect([
        'capell-app/form-builder' => new PackageData(name: 'capell-app/form-builder', type: PackageTypeEnum::Plugin, isPaid: false),
        'capell-app/newsletter' => new PackageData(name: 'capell-app/newsletter', type: PackageTypeEnum::Plugin, isPaid: false),
        'capell-app/theme-foundation' => new PackageData(name: 'capell-app/theme-foundation', type: PackageTypeEnum::Theme, themeKey: 'default', declaredRoles: [PackageRole::DefaultTheme]),
    ]));
}

it('selects the package set of the named preset without asking what is being built', function (string $preset, array $packages, array $downloads, bool $demo): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend']);
    configureInstallPresetsForTest();
    $fake = bindFakeRunInstallAction();
    $existing = createTestUser();

    artisanCommand('capell:install', [
        '--preset' => $preset,
        '--url' => 'https://hartley.test',
        '--user' => $existing->email,
        '--no-interaction' => true,
        '--no-frontend-build' => true,
        '--clear-cache' => true,
    ])
        ->doesntExpectOutputToContain('What are you building?')
        ->assertSuccessful();

    expect($fake->capturedInput->packages)->toEqualCanonicalizing($packages)
        ->and($fake->capturedInput->extraPackages)->toEqualCanonicalizing([...$downloads, 'capell-app/theme-foundation'])
        ->and($fake->capturedInput->demoContent)->toBe($demo)
        ->and($fake->capturedInput->presetKey)->toBe($preset);
})->with([
    'a preset with a free recommended extension to download' => ['site', ['capell-app/admin', 'capell-app/frontend'], ['capell-app/form-builder'], false],
    'a preset that installs only the admin and starts with sample content' => ['lean', ['capell-app/admin'], [], true],
]);

it('refuses an unknown preset and lists the valid ones before changing anything', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend']);
    configureInstallPresetsForTest();
    $fake = bindFakeRunInstallAction();
    $existing = createTestUser();

    artisanCommand('capell:install', ['--preset' => 'shopfront', '--user' => $existing->email, '--no-interaction' => true])
        ->expectsOutputToContain('Unknown install preset "shopfront"')
        ->expectsOutputToContain('Choose one of: site, lean')
        ->assertFailed();

    expect($fake->callCount)->toBe(0);
});

it('lets explicit packages override the preset package set but keeps the preset recorded', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend']);
    configureInstallPresetsForTest();
    $fake = bindFakeRunInstallAction();
    $existing = createTestUser();

    artisanCommand('capell:install', [
        '--preset' => 'site',
        '--package-mode' => 'custom',
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://hartley.test',
        '--user' => $existing->email,
        '--no-interaction' => true,
        '--no-frontend-build' => true,
        '--clear-cache' => true,
    ])->assertSuccessful();

    expect($fake->capturedInput->packages)->toBe(['capell-app/frontend'])
        ->and($fake->capturedInput->extraPackages)->not->toContain('capell-app/form-builder')
        ->and($fake->capturedInput->presetKey)->toBe('site');
});

it('refuses --preset combined with options that already choose the packages', function (string $option, mixed $value): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    configureInstallPresetsForTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', ['--preset' => 'site', $option => $value, '--no-interaction' => true])
        ->expectsOutputToContain($option)
        ->assertFailed();

    expect($fake->callCount)->toBe(0);
})->with([
    'minimal' => ['--minimal', true],
    'recommendation' => ['--recommendation', 'site'],
    'recommendation action' => ['--recommendation-action', 'skip'],
]);

it('carries --publish into the install input only when it is passed', function (bool $publish): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', ['--minimal' => true, ...($publish ? ['--publish' => true] : []), '--url' => 'https://hartley.test', '--user' => $existing->email, '--no-interaction' => true])
        ->assertSuccessful();

    expect($fake->capturedInput->publish)->toBe($publish);
})->with([[true], [false]]);

it('refuses --publish for a private site spec, whose first page is held back', function (?string $visibility): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $existing = createTestUser();
    $spec = tempnam(sys_get_temp_dir(), 'capell-spec-');
    file_put_contents($spec, json_encode($visibility === null ? ['site' => ['name' => 'Hartley']] : ['initialVisibility' => $visibility]));
    $output = new BufferedOutput;

    try {
        $exit = Artisan::call('capell:install', ['--minimal' => true, '--publish' => true, '--spec' => $spec, '--url' => 'https://hartley.test', '--user' => $existing->email, '--no-interaction' => true], $output);
    } finally {
        unlink($spec);
    }

    expect($exit)->toBe(Command::FAILURE)
        ->and($output->fetch())->toContain('cannot publish a private site spec')
        ->and($fake->callCount)->toBe(0);
})->with([
    'no visibility, which defaults to private' => [null],
    'explicitly private' => ['private'],
]);

it("refuses --publish on an installation that already exists, so editors' drafts stay unpublished", function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    $existing = createTestUser();
    Site::factory()->create();
    InstallRunState::completeInitialInstallation();
    $output = new BufferedOutput;

    $exit = Artisan::call('capell:install', ['--minimal' => true, '--publish' => true, '--url' => 'https://hartley.test', '--user' => $existing->email, '--no-interaction' => true], $output);

    expect($exit)->toBe(Command::FAILURE)
        ->and($output->fetch())->toContain('only applies to a first install')
        ->and($fake->callCount)->toBe(0);
});

it('accepts --publish with a public site spec', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $existing = createTestUser();
    $spec = tempnam(sys_get_temp_dir(), 'capell-spec-');
    file_put_contents($spec, json_encode([
        'site' => ['name' => 'Fixture Site'],
        'theme' => ['key' => 'default'],
        'pages' => [['name' => 'Home', 'slug' => 'home', 'title' => 'Home', 'pageType' => 'default']],
        'initialVisibility' => 'public',
        'acknowledgePublic' => true,
    ], JSON_THROW_ON_ERROR));

    try {
        artisanCommand('capell:install', ['--minimal' => true, '--publish' => true, '--spec' => $spec, '--url' => 'https://hartley.test', '--user' => $existing->email, '--no-interaction' => true])
            ->assertSuccessful();
    } finally {
        unlink($spec);
    }

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->publish)->toBeTrue();
});

it('reports a frontend build failure without claiming a completed handoff', function (): void {
    setupInstallTest(['capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    bindFakeRunInstallAction();
    markInstallTestPackageAsFrontend('capell-app/frontend');
    $existing = createTestUser();
    registerInstallTestFrontendCommand(1);

    artisanCommand('capell:install', ['--minimal' => true, '--url' => 'https://example.test', '--user' => $existing->email, '--no-interaction' => true])
        ->expectsOutputToContain('Retry only frontend preparation and assets')
        ->assertFailed();
});

it('keeps APP_URL and profile exports untouched when Composer preflight refuses a download', function (): void {
    setupInstallTest();
    $fake = bindFakeRunInstallAction();
    $existing = createTestUser();
    config(['capell.install_profiles' => ['owned-preflight-input' => ['packages' => ['test', 'vendor/missing']]]]);
    $envBefore = is_file(base_path('.env')) ? file_get_contents(base_path('.env')) : null;
    $profileBefore = is_file(base_path('capell-install-profiles.json')) ? file_get_contents(base_path('capell-install-profiles.json')) : null;
    bindInstallCommandPreflightProcessFactory(
        successful: false,
        output: '',
        errorOutput: 'Owned Composer preflight refusal.',
        packages: ['vendor/missing'],
    );
    artisanCommand('capell:install', [
        '--profile' => 'owned-preflight-input',
        '--production' => true,
        '--theme' => 'none',
        '--url' => 'https://owned-preflight.test:8443/blog',
        '--user' => $existing->email,
        '--update-app-url' => true,
        '--save-profile' => 'owned-preflight-export',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Owned Composer preflight refusal.')
        ->assertFailed();

    expect($fake->callCount)->toBe(0)
        ->and(is_file(base_path('.env')) ? file_get_contents(base_path('.env')) : null)->toBe($envBefore)
        ->and(is_file(base_path('capell-install-profiles.json')) ? file_get_contents(base_path('capell-install-profiles.json')) : null)->toBe($profileBefore);
});

it('reports an existing foreign page table before non-interactive installation', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();
    $repository = resolve('migrator')->getRepository();
    if ($repository->repositoryExists()) {
        DB::table('migrations')->where('migration', '2026_05_10_190832_12_create_pages_table')->delete();
    }

    $exit = Artisan::call('capell:install', [
        '--packages' => 'test', '--url' => 'https://example.test', '--user' => 'test@example.com',
        '--clear-cache' => true, '--theme' => 'foundation', '--no-interaction' => true,
    ]);
    $output = Artisan::output();
    expect($exit)->toBe(Command::FAILURE)
        ->and($output)->toContain('pages')
        ->and($fake->callCount)->toBe(0);
});

it('writes a non-interactive collision alias before invoking the install action', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();
    $fake->throwable = new RuntimeException('Stop after configuration for this test.');
    DB::table('migrations')->where('migration', '2026_05_10_190832_12_create_pages_table')->delete();
    $configPath = config_path('capell.php');
    $original = is_file($configPath) ? file_get_contents($configPath) : null;
    try {
        $exit = Artisan::call('capell:install', [
            '--packages' => 'test', '--url' => 'https://example.test', '--user' => 'test@example.com',
            '--clear-cache' => true, '--theme' => 'foundation', '--no-interaction' => true,
            '--table-alias' => ['pages=content_pages'],
        ]);
        $published = require $configPath;
        expect($exit)->toBe(Command::FAILURE)
            ->and($fake->callCount)->toBe(1)
            ->and($published['database']['table_aliases']['pages'])->toBe('content_pages');
    } finally {
        if (is_string($original)) {
            file_put_contents($configPath, $original);
        } elseif (is_file($configPath)) {
            unlink($configPath);
        }
    }
});

it('offers individual names for foreign tables in an interactive install', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();
    $fake->throwable = new RuntimeException('Stop after configuration for this test.');
    DB::table('migrations')->where('migration', '2026_05_10_190832_12_create_pages_table')->delete();
    $configPath = config_path('capell.php');
    $original = is_file($configPath) ? file_get_contents($configPath) : null;
    try {
        artisanCommand('capell:install', [
            '--packages' => 'test', '--url' => 'https://example.test', '--user' => 'test@example.com',
            '--clear-cache' => true, '--theme' => 'foundation',
        ])
            ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
            ->expectsConfirmation('Build production frontend assets now?', 'no')
            ->expectsQuestion('Some database tables already exist. How would you like to name the new tables?', 'aliases')
            ->expectsQuestion('New table name for pages', 'content_pages')
            ->expectsConfirmation('Install Capell with these settings?', 'yes')
            ->assertExitCode(Command::FAILURE);
        $published = require $configPath;
        expect($fake->callCount)->toBe(1)
            ->and($published['database']['table_aliases']['pages'])->toBe('content_pages');
    } finally {
        if (is_string($original)) {
            file_put_contents($configPath, $original);
        } elseif (is_file($configPath)) {
            unlink($configPath);
        }
    }
});

it('creates a missing SQLite database file before the wizard reads from it', function (): void {
    setupInstallTest(['capell-app/core']);
    bindFakeRunInstallAction();
    $original = config('database.default');
    $path = storage_path('framework/testing/capell-fresh-install-' . bin2hex(random_bytes(4)) . '.sqlite');
    config([
        'database.default' => 'fresh-sqlite',
        'database.connections.fresh-sqlite' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true],
    ]);

    try {
        artisanCommand('capell:install', [
            '--package-mode' => 'custom',
            '--packages' => 'capell-app/core',
            '--url' => 'https://hartley.test',
            '--name' => 'Ben',
            '--email' => 'ben@example.test',
            '--password' => 'a-long-private-password',
            '--no-seed-default-data' => true,
            '--no-interaction' => true,
        ])->run();

        expect(is_file($path))->toBeTrue();
    } finally {
        config(['database.default' => $original]);
        DB::purge('fresh-sqlite');
        if (is_file($path)) {
            unlink($path);
        }
    }
});

it('plans an install on a fresh SQLite project without creating or reading the database file', function (): void {
    setupInstallTest(['capell-app/core']);
    $fake = bindFakeRunInstallAction();
    $original = config('database.default');
    $path = storage_path('framework/testing/capell-plan-install-' . bin2hex(random_bytes(4)) . '.sqlite');
    config([
        'database.default' => 'fresh-sqlite',
        'database.connections.fresh-sqlite' => ['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true],
    ]);

    $output = new BufferedOutput;

    try {
        $exit = Artisan::call('capell:install', [
            '--package-mode' => 'custom',
            '--packages' => 'capell-app/core',
            '--url' => 'https://hartley.test',
            '--name' => 'Ben',
            '--email' => 'ben@example.test',
            '--password' => 'a-long-private-password',
            '--plan' => true,
            '--no-interaction' => true,
        ], $output);

        // A long path wraps across table rows, so compare it with the borders and padding removed.
        $flattened = preg_replace('/[│\s]+/u', '', $output->fetch());

        expect($exit)->toBe(Command::SUCCESS)
            ->and($flattened)->toContain('Thedatabasefilewillbecreatedat')
            ->and($flattened)->toContain(preg_replace('/\s+/', '', $path))
            ->and(is_file($path))->toBeFalse()
            ->and($fake->callCount)->toBe(0);
    } finally {
        config(['database.default' => $original]);
        DB::purge('fresh-sqlite');
    }
});

it('asks for the site name in the detailed --customise questionnaire and applies it', function (): void {
    setupInstallTest(['capell-app/core'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    $existing = createTestUser();

    artisanCommand('capell:install', [
        '--customise' => true,
        '--package-mode' => 'custom',
        '--packages' => 'capell-app/core',
        '--url' => 'https://hartley.test',
        '--user' => $existing->email,
        '--no-seed-default-data' => true,
        '--theme' => 'foundation',
        '--clear-cache' => true,
    ])
        ->expectsQuestion('What is the site called?', 'Hartley Dental')
        ->expectsConfirmation('Install AI / Agent Bridge developer tooling?', 'no')
        ->expectsChoice('Review or change your settings', 'install', ['install' => 'Install with these settings', 'site' => 'Change the site address', 'packages' => 'Choose packages and theme', 'administrator' => 'Change the administrator', 'customise' => 'Customise settings', 'app-url' => 'Change whether APP_URL is updated', 'profile' => 'Save these settings as a reusable profile', 'cancel' => 'Cancel'])
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertSuccessful();

    expect($fake->capturedInput->siteName)->toBe('Hartley Dental');
});

it('builds the frontend by default on a non-interactive flag-driven run', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/frontend']);
    bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', [
        '--package-mode' => 'custom',
        '--packages' => 'capell-app/core,capell-app/frontend',
        '--url' => 'https://hartley.test',
        '--user' => $existing->email,
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect($build->calls)->toBe(1);
});

it('skips the frontend build on a non-interactive flag-driven run when --no-frontend-build is passed', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/frontend']);
    bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', [
        '--package-mode' => 'custom',
        '--packages' => 'capell-app/core,capell-app/frontend',
        '--url' => 'https://hartley.test',
        '--user' => $existing->email,
        '--no-frontend-build' => true,
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect($build->calls)->toBe(0);
});
