<?php

declare(strict_types=1);

use Capell\Core\Actions\GetPluginsAction;
use Capell\Core\Actions\Install\BuildInstallRunResultAction;
use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Actions\Install\EnsureDatabaseExistsAction;
use Capell\Core\Actions\Install\GenerateSitemapAction;
use Capell\Core\Actions\Install\InstallFilamentPanelAction;
use Capell\Core\Actions\Install\PrepareInstallApplicationAction;
use Capell\Core\Actions\Install\ResolveInstallFirstPageStatusAction;
use Capell\Core\Actions\Install\RunInstallAction;
use Capell\Core\Data\Install\InstallRunResultData;
use Capell\Core\Data\Install\InstallStoppedStepData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\PackageRole;
use Capell\Core\Enums\PackageScopeEnum;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Events\CapellInstalled;
use Capell\Core\Exceptions\NonInteractiveInputRequiredException;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\DeveloperToolingInstallationState;
use Capell\Core\Support\Install\InstallHelp;
use Capell\Core\Support\Install\InstallPatchContext;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallSiteName;
use Capell\Core\Support\Install\InstallSiteTypes;
use Capell\Core\Support\Install\InstallStepExecutor;
use Capell\Core\Support\Install\RemembersInstallPatchDecision;
use Capell\Core\Support\Marketplace\InstallReceipts;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Support\Process\ArtisanSubprocessRunner;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Tests\Feature\Commands\Fixtures\ApplicationUserWithOwnCode;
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
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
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
function setupInstallTest(array $packageNames = ['test'], bool $foundationThemeAvailable = false, bool $adminAlreadyInstalled = true): array
{
    Storage::fake();
    // Tests drive the plain package checklist unless they configure install suites themselves.
    useInstallSiteTypes([]);
    bindInstallCommandHermeticProcessFactory();
    CapellCore::clearPackages();
    bindDeveloperToolingInstallationState(false);
    $fakeFileManager = new FakeMigrationFilesystem;
    app()->instance(MigrationFilesystemInterface::class, $fakeFileManager);

    Artisan::registerCommand(new TestInstallCommand('test:install'));
    // The install always builds the frontend when a frontend package is installed; tests stand in for the build.
    registerInstallTestFrontendCommand(0);
    // Most tests run as if Admin were already installed, so a new --admin-email account can be
    // sent a sign-in link; the tests of a first Admin install pass adminAlreadyInstalled: false.
    if ($adminAlreadyInstalled) {
        registerInstalledAdminSignInLinkCommand();
    }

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
        // A new administrator gets a generated password, so the install ends by issuing a sign-in link.
        ->expect(static fn (array $argv): bool => in_array('capell:user', $argv, true), times: null)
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

it('prints the install plan and exits without running steps', function (): void {
    setupInstallTest();
    CapellCore::getPackage('test')->setupCommand = 'test:install';
    CapellCore::getPackage('test')->demoCommand = 'test:install';
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--demo' => true,
        '--force' => true,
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

it('names what the User model needs in the plan, and stops the install before anything changes', function (): void {
    setupInstallTest(['capell-app/admin']);
    $fake = bindFakeRunInstallAction();
    config()->set('auth.providers.users.model', ApplicationUserWithOwnCode::class);
    $options = ['--packages' => 'capell-app/admin', '--url' => 'https://example.test', '--admin-email' => 'owner@example.test', '--theme' => 'none', '--no-interaction' => true];
    file_put_contents(base_path('.env'), "APP_URL=https://before.test\n");
    $panels = glob(app_path('Providers/Filament/*')) ?: [];

    artisanCommand('capell:install', [...$options, '--plan' => true])
        ->expectsOutputToContain('Capell Install Plan')
        ->expectsOutputToContain('use \\Spatie\\Permission\\Traits\\HasRoles;')
        ->assertSuccessful();

    artisanCommand('capell:install', $options)
        ->expectsOutputToContain(__('capell-core::install.user_model.interface'))
        ->expectsOutputToContain('use \\Spatie\\Permission\\Traits\\HasRoles;')
        ->assertFailed();

    expect($fake->callCount)->toBe(0)
        ->and(file_get_contents(base_path('.env')))->toBe("APP_URL=https://before.test\n")
        ->and(glob(app_path('Providers/Filament/*')) ?: [])->toBe($panels);
});

it('includes the asset build in the plan of a frontend install without applying it', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://example.test',
        '--plan' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Build the styles and scripts')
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Capell installation failed.')
        ->expectsOutputToContain(RuntimeException::class)
        ->expectsOutputToContain('php artisan capell:doctor')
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
        '--admin-email' => 'test@example.com',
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
    $handoffPath = storage_path('app/capell/install-handoff.json');
    if (is_file($handoffPath)) {
        unlink($handoffPath);
    }

    $output = new BufferedOutput;

    try {
        $exitCode = Artisan::call('capell:install', [
            '--packages' => 'test',
            '--url' => 'https://example.test',
            '--admin-email' => 'test@example.com',
            '--theme' => 'foundation',
            '--no-interaction' => true,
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
    $handoffPath = storage_path('app/capell/install-handoff.json');
    if (is_file($handoffPath)) {
        unlink($handoffPath);
    }

    $output = new BufferedOutput;

    try {
        $exitCode = Artisan::call('capell:install', [
            '--packages' => 'test',
            '--url' => 'https://example.test',
            '--admin-email' => 'test@example.com',
            '--theme' => 'foundation',
            '--no-interaction' => true,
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

it('attempts filament installation non-interactively when admin is selected without an installed filament panel', function (): void {
    setupInstallTest(['capell-app/admin']);
    unlink(base_path('app/Providers/Filament/AdminPanelProvider.php'));
    bindInstallCommandFilamentPanelProcessFactory(false, '', 'filament:install is unavailable.');
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/admin',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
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
        '--admin-email' => 'test@example.com',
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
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

it('does not dispatch CapellInstalled from the install itself, which imports no site spec', function (): void {
    setupInstallTest();
    createTestUser();
    bindFakeRunInstallAction();

    Event::fake([CapellInstalled::class]);

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    Event::assertNotDispatched(CapellInstalled::class);
});

it('installs filament for the admin package before completing the install', function (): void {
    setupInstallTest(['capell-app/admin'], foundationThemeAvailable: true);
    unlink(base_path('app/Providers/Filament/AdminPanelProvider.php'));
    createTestUser();
    registerInstallTestFilamentInstallCommand();
    $fake = bindFakeRunInstallAction();
    artisanCommand('capell:install', [
        '--packages' => 'capell-app/admin',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Create the required Filament admin panel during installation?', 'yes')
        ->expectsOutput('Filament panel installed')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->packages)->toBe(['capell-app/admin', 'capell-app/theme-foundation'])
        ->and(file_exists(base_path('app/Providers/Filament/AdminPanelProvider.php')))->toBeTrue();
});

it('treats a selected but uninstalled admin package as an install-time composer package', function (): void {
    setupInstallTest([]);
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
        '--admin-email' => 'test@example.com',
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
    setupInstallTest([]);
    createTestUser();
    $fake = bindFakeRunInstallAction();
    bindInstallCommandPreflightProcessFactory(false, '', 'Package capell-app/admin was not found.');

    $exitCode = Artisan::call('capell:install', [
        '--packages' => 'capell-app/admin',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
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

it('emits a redacted install handoff and always writes its machine-readable artifact to storage', function (): void {
    setupInstallTest(['test']);
    createTestUser();
    bindFakeRunInstallAction();
    $absolutePath = storage_path('app/capell/install-handoff.json');

    if (is_file($absolutePath)) {
        unlink($absolutePath);
    }

    // A new application has no storage/app/capell folder yet; the install creates it.
    if (is_dir(dirname($absolutePath)) && glob(dirname($absolutePath) . '/*') === []) {
        rmdir(dirname($absolutePath));
    }

    try {
        artisanCommand('capell:install', [
            '--packages' => 'test',
            '--url' => 'https://operator:secret@example.test/?token=private#fragment',
            '--admin-email' => 'test@example.com',
            '--theme' => 'foundation',
            '--no-interaction' => true,
        ])
            ->expectsOutputToContain('Installation complete')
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/marketplace',
        ])
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        // --force deletes every account first, so the administrator is created again.
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->newUser?->email)->toBe($user->email)
        ->and($fake->capturedInput->freshInstall)->toBeTrue()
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
        '--packages' => 'capell-app/admin,capell-app/frontend,capell-app/marketplace',
    ])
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
        '--packages' => 'capell-app/admin,capell-app/frontend,capell-app/marketplace',
    ])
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
        '--force' => true,
        '--admin-email' => 'ci-build@example.test',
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
        '--force' => true,
        '--admin-email' => 'ci-build@example.test',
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
            '--packages' => 'capell-app/core',
            '--url' => 'https://example.test',
            '--admin-email' => 'ci-build@example.test',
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
        '--admin-email' => 'ci-build@example.test',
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsChoice('Would you like to install any extra extensions?', ['vendor/described', 'vendor/undescribed'], [
            'vendor/described' => 'Described — Adds a described feature to your site.',
            'vendor/undescribed' => 'Undescribed',
        ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->packages)->toBe(['vendor/described', 'vendor/undescribed']);
});

function configureInstallSuiteForTest(bool $demo = false): void
{
    useInstallSiteTypes([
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
    ]);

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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
    ])
        ->expectsQuestion('What are you building?', 'site')
        ->expectsChoice('Recommended for Test site', ['capell-app/form-builder'], [
            'capell-app/form-builder' => 'Form Builder — Forms with an inbox. [Free]',
        ])
        ->expectsQuestion('Optional extras for Test site', ['capell-app/newsletter'])
        ->expectsConfirmation('Search for more extensions?', 'no')
        ->expectsQuestion('Which starter theme should be installed?', 'default')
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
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
        '--force' => true,
    ])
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
        ->expectsQuestion('Email', 'fresh@example.test')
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
        '--force' => true,
    ])
        ->expectsQuestion('What are you building?', 'site')
        ->expectsQuestion('Recommended for Test site', [])
        ->expectsQuestion('Optional extras for Test site', [])
        ->expectsConfirmation('Search for more extensions?', 'no')
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsQuestion('Email', 'fresh@example.test')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->demoContent)->toBeFalse()
        ->and($fake->capturedInput->newUser?->email)->toBe('fresh@example.test');
});

it('does not ask what is being built for unattended installs', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace']);
    configureInstallSuiteForTest();
    createTestUser();
    bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ])->doesntExpectOutputToContain('What are you building?')->assertExitCode(Command::SUCCESS);
});

it('falls back to the plain package checklist when the user will choose their own packages', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace']);
    configureInstallSuiteForTest();
    createTestUser();
    bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What are you building?', '__custom')
        ->expectsQuestion('What core Capell packages should be installed?', ['capell-app/admin', 'capell-app/frontend'])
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
        '--packages' => 'capell-app/admin,capell-app/frontend',
    ])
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
        ])
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        // --force deletes every account first, so the administrator is created again.
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->newUser?->email)->toBe($user->email)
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
        '--packages' => '',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'none',
    ])
        ->expectsOutput('No packages selected.')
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'capell-app/admin-extra',
        ])
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        // --force deletes every account first, so the administrator is created again.
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->newUser?->email)->toBe($user->email)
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'vendor/composer-installed-plugin',
        ])
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        // --force deletes every account first, so the administrator is created again.
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->newUser?->email)->toBe($user->email)
        ->and($fake->capturedInput->packages)->toBe([
            'capell-app/admin',
            'capell-app/frontend',
            'vendor/composer-installed-plugin',
        ]);
});

it('installs the packages ticked in the extra package checklist, support packages included', function (): void {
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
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
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        // --force deletes every account first, so the administrator is created again.
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->newUser?->email)->toBe($user->email)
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'vendor/composer-installed-plugin',
        ])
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

it('installs the demo package ticked in the extra package checklist of a demo install', function (): void {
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [
            'vendor/demo-package',
        ])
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
        ])
        ->expectsQuestion('Would you like to install any extra extensions?', [])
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
        '--force' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
    ])
        ->expectsQuestion('What core Capell packages should be installed?', [
            'capell-app/admin',
            'capell-app/frontend',
        ])
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsConfirmation('Add the Capell Filament Vite theme to AdminPanelProvider?', 'yes')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        // --force deletes every account first, so the administrator is created again.
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->newUser?->email)->toBe($user->email)
        ->and($fake->capturedInput->packages)->toContain(
            'capell-app/admin',
            'capell-app/frontend',
        );
});

it('selects every registered package when --packages=all is given', function (): void {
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
        '--packages' => 'all',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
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
        '--theme' => 'foundation',
    ])
        ->expectsQuestion('Email', 'new@example.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('New')
        ->and($fake->capturedInput->newUser?->email)->toBe('new@example.test')
        ->and($fake->capturedInput->userId)->toBeNull();
});

it('creates the first user from --admin-email with a generated password without prompting', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'ci@example.test',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Ci')
        ->and($fake->capturedInput->newUser?->email)->toBe('ci@example.test')
        ->and(strlen((string) $fake->capturedInput->newUser?->password))->toBeGreaterThanOrEqual(32)
        ->and($fake->capturedInput->userId)->toBeNull();
});

it('creates the first user from the configured install admin defaults without prompting', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    config()->set('capell.install.admin_user', [
        'name' => 'Setup Admin',
        'email' => 'setup-admin@example.test',
        'password' => 'password123',
    ]);
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--force' => true,
        '--demo' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--theme' => 'foundation',
    ])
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
        ->expectsQuestion('Email', 'admin@example.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Admin')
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
        '--force' => true,
        '--theme' => 'foundation',
    ])
        ->doesntExpectOutput('Which admin user should we use?')
        ->doesntExpectOutput('Search for an existing admin user')
        ->expectsQuestion('Email', 'fresh@example.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Fresh')
        ->and($fake->capturedInput->newUser?->email)->toBe('fresh@example.test')
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->freshInstall)->toBeTrue();
});

it('skips the fresh install confirmation when --force is passed', function (): void {
    setupInstallTest();
    createTestUser();
    Site::factory()->createOne();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--force' => true,
        '--theme' => 'foundation',
        '--admin-email' => 'forced-fresh@example.test',
    ])
        // An unexpected question fails the run, so the existing site is not asked about.
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Forced Fresh')
        ->and($fake->capturedInput->newUser?->email)->toBe('forced-fresh@example.test')
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->freshInstall)->toBeTrue();
});

it('forces creating a new admin user when reinstall confirmation enables a fresh install', function (): void {
    setupInstallTest();
    createTestUser();
    Site::factory()->createOne();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Capell is already installed. Delete all tables and data, then reinstall?', 'yes')
        ->doesntExpectOutput('Which admin user should we use?')
        ->doesntExpectOutput('Search for an existing admin user')
        ->expectsQuestion('Email', 'reinstall@example.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->newUser?->name)->toBe('Reinstall')
        ->and($fake->capturedInput->newUser?->email)->toBe('reinstall@example.test')
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->freshInstall)->toBeTrue();
});

it('allows selecting an existing admin user from the search prompt', function (): void {
    setupInstallTest();
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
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
        '--admin-email' => 'ci-assets@example.test',
        '--theme' => 'foundation',
        '--no-interaction' => true,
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
        '--admin-email' => 'ci-home-route@example.test',
        '--theme' => 'foundation',
        '--no-interaction' => true,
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
        '--admin-email' => 'ci-assets@example.test',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->assets)->toBeNull();
});

it('runs the npm build after installing a frontend package without asking', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    $fake = bindFakeRunInstallAction();

    registerInstallTestFrontendCommand(0);

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://example.test',
        '--admin-email' => 'ci-build@example.test',
        '--theme' => 'foundation',
    ])
        ->expectsOutputToContain('Build the styles and scripts')
        ->expectsOutput('Styles and scripts are ready.')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1);
});

it('fails instead of reporting a completed install when the npm build fails', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    $fake = bindFakeRunInstallAction();

    registerInstallTestFrontendCommand(1);

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://example.test',
        '--admin-email' => 'ci-build-failure@example.test',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsOutput('Frontend dependency installation or build failed.')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(1);
});

it('does not ask which caches to clear before confirming the installation', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
    ])
        ->expectsQuestion('Which starter theme should be installed?', 'default')
        ->expectsQuestion('Email', 'new@example.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->cachesToClear)->toBe([]);
});

it('does not ask for cache selection after a forced fresh install', function (): void {
    setupInstallTest();
    dropUsersTableForInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--force' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'fresh@example.test',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->freshInstall)->toBeTrue()
        ->and($fake->capturedInput->seedDatabase)->toBeFalse()
        ->and($fake->capturedInput->cachesToClear)->toBe([]);
});

it('refuses an unattended install outside local when APP_URL is empty', function (): void {
    setupInstallTest(['capell-app/frontend']);
    markInstallTestPackageAsFrontend('capell-app/frontend');
    app()->detectEnvironment(fn (): string => 'production');
    config()->set('app.url', '');
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/frontend',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('APP_URL')
        ->assertExitCode(Command::FAILURE);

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
        '--force' => true,
        '--demo' => true,
    ])
        ->expectsOutput('You are about to install Capell with a forced fresh database refresh and demo content.')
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
        'capell-app/layout-builder',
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
    // The demo administrator gets a generated password, so the install ends with a sign-in link.
    $signIn = bindInstallCommandSignInLink();

    artisanCommand('capell:install', [
        '--force' => true,
        '--demo' => true,
        '--packages' => 'all',
    ])
        ->expectsOutput('You are about to install Capell with a forced fresh database refresh and demo content.')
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
        ->and($signIn->emails)->toBe(['admin@example.test'])
        ->and($capturedInput->selectedThemeKey)->toBe('default')
        ->and($capturedInput->installDeveloperTooling)->toBeFalse()
        ->and($capturedInput->packages)->toContain(
            'capell-app/admin',
            'capell-app/frontend',
            'capell-app/welcome-tour',
            'capell-app/layout-builder',
            'capell-app/demo-kit',
            'vendor/demo-package',
        )
        ->and($capturedInput->cachesToClear)->toBe([]);

    // With debugging on, the log says which address and administrator the install settled on.
    Log::getFacadeRoot()->shouldHaveReceived('debug')
        ->with(Mockery::type('string'), Mockery::on(
            fn (mixed $context): bool => is_array($context) && ($context['site_url'] ?? null) === 'https://demo.example.test',
        ));
    Log::getFacadeRoot()->shouldHaveReceived('debug')
        ->with(Mockery::type('string'), Mockery::on(
            fn (mixed $context): bool => is_array($context) && ($context['email'] ?? null) === 'admin@example.test',
        ));
});

it('generates the sitemap whenever the sitemap command is installed', function (bool $sitemapInstalled): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();
    if ($sitemapInstalled) {
        // Added to the running console application, as an installed package's command would be.
        $kernel = resolve(Kernel::class);
        new ReflectionMethod($kernel, 'getArtisan')->invoke($kernel)
            ->add(new ClosureCommand(GenerateSitemapAction::COMMAND, fn (): int => Command::SUCCESS));
    }

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->generateSitemap)->toBe($sitemapInstalled)
        ->and($fake->capturedInput->generateStaticSite)->toBeFalse();
})->with(['sitemap command installed' => [true], 'no sitemap command' => [false]]);

it('does not rerun boost install when developer tooling is already installed', function (): void {
    setupInstallTest();
    bindDeveloperToolingInstallationState(true);
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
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
        ->expectsQuestion('Email', 'new@example.test')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput)->not()->toBeNull()
        ->and($fake->capturedInput->installDeveloperTooling)->toBeFalse()
        ->and($fake->capturedInput->configureBoostDeveloperTooling)->toBeFalse();
});

it('installs a one-site, one-language demo when --demo is given', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--demo' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->demoContent)->toBeTrue()
        ->and($fake->capturedInput->seedDefaultData)->toBeTrue()
        ->and($fake->capturedInput->demoLanguages)->toBe(['en'])
        ->and($fake->capturedInput->demoSites)->toBe([InstallSiteName::fallback()]);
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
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
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->seedDefaultData)->toBeTrue();
});

it('does not run the application database seeder by default from the console install command', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->seedDatabase)->toBeFalse();
});

it('passes freshInstall=true to InstallInputData when --force and --demo are given', function (): void {
    setupInstallTest();
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--force' => true,
        '--demo' => true,
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        // --force deletes every account first, so the administrator is created again.
        ->and($fake->capturedInput->userId)->toBeNull()
        ->and($fake->capturedInput->newUser?->email)->toBe($user->email)
        ->and($fake->capturedInput->demoContent)->toBeTrue()
        ->and($fake->capturedInput->demoLanguages)->toBe(['en'])
        ->and($fake->capturedInput->demoSites)->toBe([InstallSiteName::fallback()])
        ->and($fake->capturedInput->freshInstall)->toBeTrue();
});

it('passes multiple packages to InstallInputData', function (): void {
    setupInstallTest(['test1', 'test2']);
    createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test1,test2',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
    ])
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
        '--admin-email' => 'test@example.com',
    ])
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
        '--admin-email' => 'test@example.com',
    ])
        ->expectsQuestion('Which starter theme should be installed?', 'none')
        ->expectsConfirmation('Install Capell with these settings?', 'yes')
        ->expectsConfirmation('Would you like to star our repo on GitHub?', 'no')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->selectedThemeKey)->toBeNull();
});

it('leaves application files and install actions untouched when the final review is declined', function (): void {
    setupInstallTest(['capell-app/admin', 'capell-app/frontend']);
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
            '--admin-email' => 'review@example.test',
            '--theme' => 'none',
        ])
            ->expectsConfirmation('Create the required Filament admin panel during installation?', 'yes')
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

        /** @var list<bool> */
        public array $remembers = [];
    };

    app()->instance(ArtisanSubprocessRunner::class, new ArtisanSubprocessRunner(new readonly class($issued, $exitCode) implements ProcessFactoryInterface
    {
        public function __construct(private object $issued, private int $exitCode) {}

        public function make(array|string $command, ?string $cwd = null, ?array $environment = null): FakeProcess
        {
            $argv = is_array($command) ? array_values($command) : [$command];
            $position = array_search('capell:user', $argv, true);

            if ($position === false) {
                return new FakeProcess($argv, 0, '');
            }

            $this->issued->emails[] = (string) ($argv[$position + 1] ?? '');
            $this->issued->appUrls[] = $environment['APP_URL'] ?? null;
            $this->issued->remembers[] = in_array('--remember', $argv, true);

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
    $artisan->add(new ClosureCommand('capell:user {email}', static fn (): int => 0));
}

it('asks only for the email on the default path, then ends with the site and a sign-in link', function (string $environment, bool $staysSignedIn): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/marketplace'], foundationThemeAvailable: true);
    app()->detectEnvironment(static fn (): string => $environment);
    CapellCore::getPackage('capell-app/marketplace')->requirements = ['capell-app/admin', 'capell-app/core'];
    configureInstallSuiteForTest(demo: true);
    useInstallSiteTypes(['marketing' => resolve(InstallSiteTypes::class)->siteTypes()['site']]);
    config()->set('app.url', 'https://hartley.test');
    $fake = bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $signIn = bindInstallCommandSignInLink();

    // A question this list does not name fails the run, so the email is the only one asked.
    artisanCommand('capell:install')
        ->expectsQuestion('Email', 'ben.hartley@example.test')
        ->doesntExpectOutputToContain("What is the site's address?")
        ->doesntExpectOutputToContain('Start with sample content')
        ->expectsOutputToContain('https://hartley.test/admin/sign-in-link?user=1&signature=one-time')
        ->assertSuccessful();

    expect($fake->callCount)->toBe(1)
        ->and($build->calls)->toBe(1)
        ->and($signIn->emails)->toBe(['ben.hartley@example.test'])
        // On a local site whoever installed it stays signed in: nobody saw the password it was given.
        // Anywhere else the link lasts one session.
        ->and($signIn->remembers)->toBe([$staysSignedIn])
        // Guided setup asks for the name once, so the install leaves it to the application's own.
        ->and($fake->capturedInput->siteName)->toBeNull()
        ->and($fake->capturedInput->suiteKey)->toBe('marketing')
        ->and($fake->capturedInput->siteUrl)->toBe('https://hartley.test')
        // Sample content is only added with --demo, even when the chosen site type starts with it.
        ->and($fake->capturedInput->demoContent)->toBeFalse()
        ->and($fake->capturedInput->demoSites)->toBeNull()
        ->and($fake->capturedInput->newUser?->email)->toBe('ben.hartley@example.test')
        ->and($fake->capturedInput->newUser?->name)->toBe('Ben Hartley')
        ->and(mb_strlen((string) $fake->capturedInput->newUser?->password))->toBeGreaterThanOrEqual(32)
        ->and($fake->capturedInput->packages)->toContain('capell-app/admin', 'capell-app/frontend')
        ->and($fake->capturedInput->extraPackages)->toContain('capell-app/form-builder')
        ->and($fake->capturedInput->extraPackages)->not->toContain('capell-app/newsletter')
        ->and($fake->capturedInput->installDeveloperTooling)->toBeFalse()
        ->and($fake->capturedInput->installWelcomeRoute)->toBeTrue();
})->with([
    'a local site' => ['local', true],
    'a site that is not local' => ['testing', false],
]);

it('takes the site name and site type from their options and still asks only for the email', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/theme-business', 'capell-app/theme-knowledge'], foundationThemeAvailable: true);
    foreach (['business', 'knowledge'] as $theme) {
        CapellCore::getPackage('capell-app/theme-' . $theme)->type = PackageTypeEnum::Theme;
        CapellCore::getPackage('capell-app/theme-' . $theme)->themeKey = $theme;
    }

    useInstallSiteTypes([
        'marketing' => ['label' => 'Brochure', 'description' => 'A brochure site.', 'packages' => ['capell-app/admin', 'capell-app/frontend'], 'theme' => 'business', 'demo' => true, 'order' => 10],
        'docs' => ['label' => 'Help centre', 'description' => 'A help centre.', 'packages' => ['capell-app/admin', 'capell-app/frontend'], 'theme' => 'knowledge', 'demo' => true, 'order' => 20],
    ]);
    config()->set('app.url', 'https://hartley.test');
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    bindInstallCommandSignInLink();

    artisanCommand('capell:install', ['--site-name' => 'Hartley Help', '--site-type' => 'docs'])
        ->expectsQuestion('Email', 'ben@example.test')
        ->assertSuccessful();

    // Business is also installed, so a theme question would have had two answers to offer.
    expect($fake->capturedInput->siteName)->toBe('Hartley Help')
        ->and($fake->capturedInput->selectedThemeKey)->toBe('knowledge');
});

/** The site type names a theme the catalogue sells; the catalogue also lists free Foundation. */
function useSiteTypeWithPaidTheme(): void
{
    useInstallSiteTypes([
        'marketing' => ['label' => 'Brochure', 'description' => 'A brochure site.', 'packages' => ['capell-app/admin', 'capell-app/frontend'], 'theme' => 'business', 'demo' => false, 'order' => 10],
    ]);
    GetPluginsAction::mock()->shouldReceive('handle')->andReturn(collect([
        'capell-app/theme-foundation' => new PackageData(name: 'capell-app/theme-foundation', type: PackageTypeEnum::Theme, themeKey: 'default', isPaid: false, declaredRoles: [PackageRole::DefaultTheme]),
        'capell-app/theme-business' => new PackageData(name: 'capell-app/theme-business', type: PackageTypeEnum::Theme, themeKey: 'business', isPaid: true, installState: 'purchase_required'),
    ]));
}

it('starts an unattended install from a free theme when the site type names one the catalogue sells', function (array $arguments): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend']);
    useSiteTypeWithPaidTheme();
    $fake = bindFakeRunInstallAction();
    bindInstallCommandSignInLink();

    artisanCommand('capell:install', [
        '--url' => 'https://hartley.test',
        '--no-interaction' => true,
        ...$arguments,
    ])->assertSuccessful();

    expect($fake->capturedInput->selectedThemeKey)->toBe('default')
        ->and($fake->capturedInput->extraPackages)->not->toContain('capell-app/theme-business');
})->with([
    'named site type' => [['--site-type' => 'marketing', '--admin-email' => 'owner@example.test']],
    'email only, which takes the default site type' => [['--admin-email' => 'owner@example.test']],
]);

it("installs the theme named with --theme instead of the site type's theme", function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend', 'capell-app/theme-business', 'capell-app/theme-knowledge'], foundationThemeAvailable: true);
    foreach (['business', 'knowledge'] as $theme) {
        CapellCore::getPackage('capell-app/theme-' . $theme)->type = PackageTypeEnum::Theme;
        CapellCore::getPackage('capell-app/theme-' . $theme)->themeKey = $theme;
    }

    useInstallSiteTypes([
        'marketing' => ['label' => 'Brochure', 'description' => 'A brochure site.', 'packages' => ['capell-app/admin', 'capell-app/frontend'], 'theme' => 'business', 'demo' => true, 'order' => 10],
        'docs' => ['label' => 'Help centre', 'description' => 'A help centre.', 'packages' => ['capell-app/admin', 'capell-app/frontend'], 'theme' => 'knowledge', 'demo' => true, 'order' => 20],
    ]);
    config()->set('app.url', 'https://hartley.test');
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    bindInstallCommandSignInLink();

    artisanCommand('capell:install', ['--theme' => 'business', '--site-type' => 'docs'])
        ->expectsQuestion('Email', 'ben@example.test')
        ->assertSuccessful();

    // The help centre starts from Knowledge; --theme wins.
    expect($fake->capturedInput->selectedThemeKey)->toBe('business');
});

it('asks only for the email on a fresh application where this run adds Admin, and issues the link afterwards', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true, adminAlreadyInstalled: false);
    configureInstallSuiteForTest(demo: true);
    config()->set('app.url', 'https://hartley.test');
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $signIn = bindInstallCommandSignInLink();

    expect(Artisan::all())->not->toHaveKey('capell:user');

    artisanCommand('capell:install', ['--site-type' => 'site'])
        ->expectsQuestion('Email', 'ben@example.test')
        ->expectsOutputToContain('https://hartley.test/admin/sign-in-link?user=1&signature=one-time')
        ->assertSuccessful();

    expect($signIn->emails)->toBe(['ben@example.test'])
        ->and($fake->capturedInput->newUser?->email)->toBe('ben@example.test');
});

it('accepts --admin-email alone on a fresh application where this run adds Admin', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();
    $signIn = bindInstallCommandSignInLink();

    artisanCommand('capell:install', ['--packages' => 'capell-app/admin,capell-app/frontend', '--admin-email' => 'ben@example.test', '--url' => 'https://hartley.test', '--no-interaction' => true])
        ->expectsOutputToContain('https://hartley.test/admin/sign-in-link?user=1&signature=one-time')
        ->assertSuccessful();

    expect($signIn->emails)->toBe(['ben@example.test'])
        ->and($fake->capturedInput->newUser?->name)->toBe('Ben')
        ->and(mb_strlen((string) $fake->capturedInput->newUser?->password))->toBeGreaterThanOrEqual(32);
});

it('starts an unattended --admin-email install from the default site type so this run adds Admin and ends with a link', function (): void {
    setupInstallTest(['capell-app/core'], foundationThemeAvailable: true);
    configureInstallSuiteForTest(demo: true);
    useInstallSiteTypes(['marketing' => resolve(InstallSiteTypes::class)->siteTypes()['site']]);
    $fake = bindFakeRunInstallAction();
    $signIn = bindInstallCommandSignInLink();

    artisanCommand('capell:install', ['--admin-email' => 'ben@example.test', '--url' => 'https://hartley.test', '--no-interaction' => true])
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
        artisanCommand('capell:install', ['--packages' => 'capell-app/admin,capell-app/frontend', '--admin-email' => 'ben@example.test', '--no-interaction' => true])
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
    // An existing site now needs --force, which starts from an empty database, so this starts
    // from no pages and checks the claim follows what the run itself added.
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

    $command = artisanCommand('capell:install', ['--packages' => 'capell-app/admin,capell-app/frontend', '--demo' => true, '--admin-email' => 'ben@example.test', '--url' => 'https://hartley.test', '--no-interaction' => true]);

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
        artisanCommand('capell:install', ['--packages' => 'capell-app/admin,capell-app/frontend', '--admin-email' => 'ben@example.test', '--no-interaction' => true])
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

    artisanCommand('capell:install', ['--admin-email' => $existing->email, '--site-name' => 'Hartley Dental'])
        ->expectsQuestion("What is the site's address?", 'https://hartley.test')
        ->assertSuccessful();

    expect($fake->capturedInput->siteUrl)->toBe('https://hartley.test');
});

it('asks only for an email and generates the password even when this install adds no Admin', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    configureInstallSuiteForTest(demo: false);
    $siteTypes = resolve(InstallSiteTypes::class)->siteTypes();
    $siteTypes['site']['packages'] = ['capell-app/frontend'];
    useInstallSiteTypes($siteTypes);
    config()->set('app.url', 'https://hartley.test');

    $fake = bindFakeRunInstallAction();
    bindInstallCommandFrontendBuild();

    artisanCommand('capell:install', ['--site-type' => 'site'])
        ->expectsQuestion('Email', 'ben@example.test')
        ->assertSuccessful();

    expect(mb_strlen((string) $fake->capturedInput->newUser?->password))->toBeGreaterThanOrEqual(32)
        ->and($fake->capturedInput->demoContent)->toBeFalse();
});

it('lists only the eleven install options in help, none of them marked advanced', function (): void {
    $options = resolve(Kernel::class)->all()['capell:install']->getDefinition()->getOptions();
    $advanced = array_keys(array_filter(
        $options,
        static fn (InputOption $option): bool => str_starts_with($option->getDescription(), 'Advanced:'),
    ));

    expect(array_keys($options))->toEqualCanonicalizing(['site-type', 'packages', 'theme', 'site-name', 'url', 'admin-email', 'demo', 'force', 'plan', 'panel', 'open'])
        ->and($advanced)->toBe([]);
});

it('rejects the removed package selection options', function (string $option, mixed $value): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    $fake = bindFakeRunInstallAction();

    expect(fn (): int => Artisan::call('capell:install', [$option => $value, '--no-interaction' => true]))
        ->toThrow(InvalidOptionException::class, sprintf('The "%s" option does not exist.', $option));

    expect($fake->callCount)->toBe(0);
})->with([
    'minimal' => ['--minimal', true],
    'profile' => ['--profile', 'agency'],
    'recommendation' => ['--recommendation', 'site'],
    'recommendation action' => ['--recommendation-action', 'skip'],
    'package mode' => ['--package-mode', 'all'],
    'all packages' => ['--all-packages', true],
    'save profile' => ['--save-profile', 'agency'],
]);

function configureInstallPresetsForTest(): void
{
    useInstallSiteTypes([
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
    ]);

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
        '--site-type' => $preset,
        '--url' => 'https://hartley.test',
        '--admin-email' => $existing->email,
        '--no-interaction' => true,
    ])
        ->doesntExpectOutputToContain('What are you building?')
        ->assertSuccessful();

    expect($fake->capturedInput->packages)->toEqualCanonicalizing($packages)
        ->and($fake->capturedInput->extraPackages)->toEqualCanonicalizing([...$downloads, 'capell-app/theme-foundation'])
        ->and($fake->capturedInput->demoContent)->toBe($demo)
        ->and($fake->capturedInput->presetKey)->toBe($preset);
})->with([
    'a preset with a free recommended extension to download' => ['site', ['capell-app/admin', 'capell-app/frontend'], ['capell-app/form-builder'], false],
    // A preset's sample content is only added with --demo.
    'a preset that installs only the admin and suggests sample content' => ['lean', ['capell-app/admin'], [], false],
]);

it('refuses an unknown preset and lists the valid ones before changing anything', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin', 'capell-app/frontend']);
    configureInstallPresetsForTest();
    $fake = bindFakeRunInstallAction();
    $existing = createTestUser();

    artisanCommand('capell:install', ['--site-type' => 'shopfront', '--admin-email' => $existing->email, '--no-interaction' => true])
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
        '--site-type' => 'site',
        '--packages' => 'capell-app/frontend',
        '--url' => 'https://hartley.test',
        '--admin-email' => $existing->email,
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect($fake->capturedInput->packages)->toBe(['capell-app/frontend'])
        ->and($fake->capturedInput->extraPackages)->not->toContain('capell-app/form-builder')
        ->and($fake->capturedInput->presetKey)->toBe('site');
});

it('reports a frontend build failure without claiming a completed handoff', function (): void {
    setupInstallTest(['capell-app/admin', 'capell-app/frontend'], foundationThemeAvailable: true);
    bindFakeRunInstallAction();
    markInstallTestPackageAsFrontend('capell-app/frontend');
    $existing = createTestUser();
    registerInstallTestFrontendCommand(1);
    $handoffPath = storage_path('app/capell/install-handoff.json');

    if (is_file($handoffPath)) {
        unlink($handoffPath);
    }

    artisanCommand('capell:install', ['--packages' => 'capell-app/admin,capell-app/frontend', '--theme' => 'foundation', '--url' => 'https://example.test', '--admin-email' => $existing->email, '--no-interaction' => true])
        ->expectsOutputToContain('Retry only frontend preparation and assets')
        ->assertFailed();

    expect(is_file($handoffPath))->toBeFalse();
});

it('keeps APP_URL untouched when Composer preflight refuses a download', function (): void {
    setupInstallTest();
    $fake = bindFakeRunInstallAction();
    $existing = createTestUser();
    file_put_contents(base_path('.env'), "APP_URL=https://before.test\n");
    bindInstallCommandPreflightProcessFactory(
        successful: false,
        output: '',
        errorOutput: 'Owned Composer preflight refusal.',
        packages: ['capell-app/marketplace'],
    );
    artisanCommand('capell:install', [
        '--packages' => 'test,capell-app/marketplace',
        '--theme' => 'none',
        '--url' => 'https://owned-preflight.test:8443/blog',
        '--admin-email' => $existing->email,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Owned Composer preflight refusal.')
        ->assertFailed();

    expect($fake->callCount)->toBe(0)
        ->and(file_get_contents(base_path('.env')))->toBe("APP_URL=https://before.test\n");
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
        '--packages' => 'test', '--url' => 'https://example.test', '--admin-email' => 'test@example.com', '--theme' => 'foundation', '--no-interaction' => true,
    ]);
    $output = Artisan::output();
    expect($exit)->toBe(Command::FAILURE)
        ->and($output)->toContain('pages')
        ->and($fake->callCount)->toBe(0);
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
            '--packages' => 'test', '--url' => 'https://example.test', '--admin-email' => 'test@example.com', '--theme' => 'foundation',
        ])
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
            '--packages' => 'capell-app/core',
            '--url' => 'https://hartley.test',
            '--admin-email' => 'ben@example.test',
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
            '--packages' => 'capell-app/core',
            '--url' => 'https://hartley.test',
            '--admin-email' => 'ben@example.test',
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

it('builds the frontend by default on a non-interactive flag-driven run', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/frontend']);
    bindFakeRunInstallAction();
    $build = bindInstallCommandFrontendBuild();
    $existing = createTestUser();

    artisanCommand('capell:install', [
        '--packages' => 'capell-app/core,capell-app/frontend',
        '--url' => 'https://hartley.test',
        '--admin-email' => $existing->email,
        '--no-interaction' => true,
    ])->assertSuccessful();

    expect($build->calls)->toBe(1);
});

it('rejects every removed install option', function (string $option): void {
    setupInstallTest();
    $fake = bindFakeRunInstallAction();

    expect(fn () => Artisan::call('capell:install', [$option => true, '--no-interaction' => true]))
        ->toThrow(InvalidOptionException::class, sprintf('The "%s" option does not exist.', $option));

    expect($fake->callCount)->toBe(0);
})->with([
    '--email', '--name', '--password', '--allow-demo-credentials', '--user', '--fresh', '--customise',
    '--sites', '--languages', '--spec', '--publish', '--production', '--seed', '--no-seed-default-data',
    '--handoff-json', '--update-app-url', '--build-assets', '--no-frontend-build', '--table-prefix',
    '--table-alias', '--remove-installer', '--role-users', '--role-user-password', '--no-side-effects',
    '--clear-cache', '--generate-sitemap', '--install-welcome-route', '--developer-tooling', '--no-boost-install',
]);

it('refuses to install unattended over an existing site without --force', function (): void {
    setupInstallTest();
    Site::factory()->createOne();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'owner@example.test',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Capell is already installed here. Pass --force')
        ->expectsOutputToContain('capell:upgrade')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0);
});

it('asks before deleting an existing site in an interactive install and stops when declined', function (array $mode): void {
    setupInstallTest();
    Site::factory()->createOne();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        ...$mode,
        '--url' => 'https://example.test',
        '--admin-email' => 'owner@example.test',
    ])
        ->expectsConfirmation('Capell is already installed. Delete all tables and data, then reinstall?', 'no')
        ->expectsOutputToContain('capell:upgrade')
        ->assertExitCode(Command::FAILURE);

    expect($fake->callCount)->toBe(0)
        ->and(Site::query()->count())->toBe(1);
})->with([
    'the default install, which has no review confirmation' => [[]],
    'an install with named packages' => [['--packages' => 'test']],
]);

it('reinstalls over an existing site unattended with --force', function (): void {
    setupInstallTest();
    Site::factory()->createOne();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'owner@example.test',
        '--force' => true,
        '--no-interaction' => true,
    ])->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1)
        ->and($fake->capturedInput->freshInstall)->toBeTrue();
});

it('refuses --force when APP_ENV is production', function (): void {
    setupInstallTest();
    app()->detectEnvironment(fn (): string => 'production');
    $fake = bindFakeRunInstallAction();

    try {
        artisanCommand('capell:install', [
            '--packages' => 'test',
            '--url' => 'https://example.test',
            '--admin-email' => 'owner@example.test',
            '--force' => true,
        ])
            ->expectsOutputToContain('Refusing --force: APP_ENV is production')
            ->assertExitCode(Command::FAILURE);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }

    expect($fake->callCount)->toBe(0);
});

it('creates the --admin-email account with a generated password', function (): void {
    setupInstallTest();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'jo.bloggs@example.test',
        '--no-interaction' => true,
    ])->assertExitCode(Command::SUCCESS);

    $newUser = $fake->capturedInput->newUser;

    expect($newUser)->not->toBeNull()
        ->and($newUser?->email)->toBe('jo.bloggs@example.test')
        ->and($newUser?->name)->toBe('Jo Bloggs')
        ->and(strlen((string) $newUser?->password))->toBeGreaterThanOrEqual(32)
        ->and($fake->capturedInput->userId)->toBeNull();
});

it('uses an existing account named with --admin-email as it is', function (): void {
    setupInstallTest();
    $user = createTestUser();
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'test@example.com',
        '--no-interaction' => true,
    ])->assertExitCode(Command::SUCCESS);

    expect($fake->capturedInput->userId)->toBe($user->getKey())
        ->and($fake->capturedInput->newUser)->toBeNull();
});

it('installs with --url on an application that has no .env file and asks for APP_URL to be set by hand', function (): void {
    setupInstallTest();
    $fake = bindFakeRunInstallAction();

    expect(is_file(base_path('.env')))->toBeFalse();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--admin-email' => 'owner@example.test',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Set APP_URL=https://example.test in your environment')
        ->assertExitCode(Command::SUCCESS);

    expect($fake->callCount)->toBe(1);
});

it('reinstalls with --force over the current administrator by creating the account again', function (): void {
    setupInstallTest(['capell-app/core', 'capell-app/admin']);
    $existing = createTestUser();
    $signIn = bindInstallCommandSignInLink();
    // The real install runs with every step a no-op except the administrator step. The fresh-install
    // step stands in for db:wipe by deleting the account, as the real wipe would.
    $real = new InstallStepExecutor;
    app()->instance(InstallStepExecutor::class, new readonly class($real)
    {
        public function __construct(private InstallStepExecutor $real) {}

        public function execute(string $stepKey, InstallRunState $state): InstallRunState
        {
            if ($stepKey === InstallPlan::STEP_PREPARE_FRESH_INSTALL) {
                User::query()->delete();
            }

            return $stepKey === InstallPlan::STEP_RESOLVE_USER ? $this->real->execute($stepKey, $state) : $state;
        }
    });

    artisanCommand('capell:install', [
        '--force' => true,
        '--packages' => 'capell-app/admin',
        '--theme' => 'none',
        '--url' => 'https://example.test',
        '--admin-email' => $existing->email,
        '--no-interaction' => true,
    ])->assertSuccessful();

    $administrator = User::query()->where('email', $existing->email)->sole();

    expect($administrator->getKey())->not->toBe($existing->getKey())
        ->and($signIn->emails)->toBe([$existing->email]);
});

it('refuses a new --admin-email account when the install adds no Admin to issue its sign-in link', function (): void {
    setupInstallTest(['test'], adminAlreadyInstalled: false);
    $fake = bindFakeRunInstallAction();

    artisanCommand('capell:install', [
        '--packages' => 'test',
        '--theme' => 'none',
        '--url' => 'https://example.test',
        '--admin-email' => 'new@example.test',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Add capell-app/admin to --packages')
        ->assertFailed();

    expect($fake->callCount)->toBe(0);
});

it('holds the receipt bundle for the packages it installs, and refuses one for another installation before any step', function (string $instance, int $exit): void {
    setupInstallTest(['test']);
    $fake = bindFakeRunInstallAction();
    config()->set('capell.extensions.marketplace_instance_id', 'ddda8b4c-3850-4d20-9cf4-460c9364c413');
    $receipt = ['receipt_version' => 2, 'composer_name' => 'Vendor/Licensed', 'instance_id' => $instance];
    $bundle = tempnam(sys_get_temp_dir(), 'capell-receipts-');
    file_put_contents($bundle, json_encode(['bundle_version' => 1, 'instance_id' => $instance, 'installed_receipts' => [$receipt]], JSON_THROW_ON_ERROR));
    config()->set('capell.extensions.marketplace_receipts', $bundle);
    $output = new BufferedOutput;

    $code = Artisan::call('capell:install', [
        '--packages' => 'test',
        '--url' => 'https://example.test',
        '--force' => true,
        '--admin-email' => 'ci-build@example.test',
        '--no-interaction' => true,
    ], $output);

    expect($code)->toBe($exit)
        ->and($fake->callCount)->toBe($exit === Command::SUCCESS ? 1 : 0)
        // Held only, never trusted here: the authorisation check verifies it when vendor/licensed installs.
        ->and(resolve(InstallReceipts::class)->for('vendor/licensed'))->toBe($exit === Command::SUCCESS ? $receipt : null);
    if ($exit !== Command::SUCCESS) {
        expect($output->fetch())->toContain('issued for a different installation');
    }

    unlink($bundle);
})->with([
    'this installation' => ['ddda8b4c-3850-4d20-9cf4-460c9364c413', Command::SUCCESS],
    'another installation' => ['another-instance', Command::FAILURE],
]);

/** @return array{int, string} */
function runInstallForHelp(array $options): array
{
    $output = new BufferedOutput;
    $exitCode = resolve(Kernel::class)->call('capell:install', $options, $output);

    return [$exitCode, $output->fetch()];
}

it('ends a failed installation with a text to ask for help with, without anything private', function (): void {
    setupInstallTest();
    createTestUser();
    $fake = bindFakeRunInstallAction();
    $fake->throwable = new PDOException("SQLSTATE[HY000] [1045] Access denied for user 'huber_live'@'10.0.4.7' (using password: YES) in /home/petra/huber/config/database.php (Connection: mysql, Host: db.huber.de, Database: huber_live, SQL: select 1)");

    [$exitCode, $output] = runInstallForHelp([
        '--packages' => 'test',
        '--url' => 'https://shop.huber.test',
        '--admin-email' => 'test@example.com',
        '--theme' => 'foundation',
        '--no-interaction' => true,
    ]);
    [$forThePerson, $help] = explode((string) __('capell-core::install_help.heading'), $output, 2);

    // The person still reads the whole error on their own screen, and what to do next.
    expect($exitCode)->toBe(Command::FAILURE)
        ->and($forThePerson)->toContain('huber_live')->toContain('php artisan capell:install')
        ->and($help)->toContain('SQLSTATE[HY000] [1045] Access denied')
        ->toContain(InstallHelp::formUrl())
        ->not->toContain('huber')->not->toContain('petra')->not->toContain('10.0.4.7')->not->toContain('test@example.com');
});

it('offers help for an error that comes before the first step', function (): void {
    setupInstallTest();
    app()->bind(EnsureDatabaseExistsAction::class, static fn (): object => new class
    {
        public function handle(): never
        {
            throw new PDOException('SQLSTATE[HY000] [2002] Connection refused');
        }
    });

    [$exitCode, $output] = runInstallForHelp(['--packages' => 'test', '--url' => 'https://example.test', '--no-interaction' => true]);

    expect($exitCode)->toBe(Command::FAILURE)
        ->and($output)->toContain((string) __('capell-core::install.failure.title'))
        ->toContain(InstallHelp::BEFORE_FIRST_STEP)
        ->toContain('Error: SQLSTATE[HY000] [2002] Connection refused')
        ->toContain(InstallHelp::formUrl());
});

it('names the step that stopped now, not one an earlier run stopped at', function (string $action): void {
    setupInstallTest();
    InstallRunState::recordStoppedStep(new InstallStoppedStepData(InstallPlan::STEP_GENERATE_SITEMAP, 'Generate sitemap', 'php artisan capell:install'));
    createTestUser();
    app()->bind($action, static fn (): object => new class
    {
        public function handle(): never
        {
            throw new RuntimeException('Permission denied');
        }
    });
    bindFakeRunInstallAction();

    [$exitCode, $output] = runInstallForHelp(['--packages' => 'test', '--url' => 'https://example.test', '--admin-email' => 'test@example.com', '--theme' => 'foundation', '--no-interaction' => true]);

    expect($exitCode)->toBe(Command::FAILURE)
        ->and($output)->toContain('Step: ' . InstallHelp::BEFORE_FIRST_STEP)
        // The words for the person name no other step than the form does.
        ->not->toContain('Generate sitemap');
    InstallRunState::clearStoppedStep();
})->with([
    'before the questions' => [EnsureDatabaseExistsAction::class],
    'while the application is prepared' => [PrepareInstallApplicationAction::class],
]);

it('offers help when it refuses the options it was given', function (array $options, string $reason): void {
    setupInstallTest();

    [$exitCode, $output] = runInstallForHelp([...$options, '--no-interaction' => true]);

    expect($exitCode)->toBe(Command::FAILURE)
        ->and($output)->toContain(InstallHelp::formUrl())
        // Whoever reads the form learns what was refused, not only that something was.
        ->toContain('Error: ' . $reason);
})->with([
    'an unknown site type' => [['--site-type' => 'huber'], 'Unknown install preset'],
    'an unknown panel' => [['--panel' => 'huber', '--admin-email' => 'owner@example.test'], 'No single Filament panel provider'],
]);

it('goes on as before when the address of the database cannot be read', function (): void {
    setupInstallTest();
    config(['database.connections.' . config('database.default') . '.url' => 'mysql://petra:winter#/?2026@db.huber.de:x/huber']);

    [$exitCode] = runInstallForHelp(['--plan' => true, '--packages' => 'test', '--url' => 'https://example.test', '--no-interaction' => true]);

    expect($exitCode)->toBe(Command::SUCCESS);
});

it('says what stopped it even when nothing can be written to the log', function (string $action): void {
    setupInstallTest();
    createTestUser();
    bindFakeRunInstallAction();
    app()->bind($action, static fn (): object => new class
    {
        public function handle(mixed ...$given): never
        {
            throw new RuntimeException('Permission denied');
        }
    });
    app()->instance(ExceptionHandler::class, new class(app()) extends Handler
    {
        #[Override]
        public function report(Throwable $e): never
        {
            throw new UnexpectedValueException('The log could not be opened');
        }
    });

    [$exitCode, $output] = runInstallForHelp(['--packages' => 'test', '--url' => 'https://example.test', '--admin-email' => 'test@example.com', '--theme' => 'foundation', '--no-interaction' => true]);

    expect($exitCode)->toBe(Command::FAILURE)
        ->and($output)->toContain((string) __('capell-core::install.failure.title'))
        ->toContain('Permission denied')
        ->toContain(InstallHelp::formUrl());
})->with([
    'before the first step' => [EnsureDatabaseExistsAction::class],
    'while the application is prepared' => [PrepareInstallApplicationAction::class],
]);

it('offers no help to a person who stopped the installation themselves', function (): void {
    setupInstallTest(['capell-app/admin']);
    unlink(base_path('app/Providers/Filament/AdminPanelProvider.php'));
    bindFakeRunInstallAction();

    artisanCommand('capell:install', ['--packages' => 'capell-app/admin', '--url' => 'https://example.test', '--theme' => 'foundation'])
        ->expectsConfirmation('Create the required Filament admin panel during installation?', 'no')
        ->doesntExpectOutputToContain(InstallHelp::ISSUE_URL)
        ->assertExitCode(Command::FAILURE);
});
