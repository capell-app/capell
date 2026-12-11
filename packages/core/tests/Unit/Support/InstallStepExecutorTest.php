<?php

declare(strict_types=1);

use BezhanSalleh\FilamentShield\FilamentShieldServiceProvider;
use Capell\Admin\Actions\CreateDefaultPagesAction;
use Capell\Admin\Actions\SyncCapellPermissionsAction;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Enums\PermissionSyncMode;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Core\Actions\DemoPackageAction;
use Capell\Core\Actions\Install\CallArtisanCommandAction;
use Capell\Core\Actions\Install\ClearCachesAction;
use Capell\Core\Actions\Install\PrepareEnvironmentAction;
use Capell\Core\Actions\Install\RequireExtraPackagesAction;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Contracts\AdminPermissionSynchronizer;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\Install\ArtisanCommandResultData;
use Capell\Core\Data\Install\InstallStoppedStepData;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Events\CapellInstallationCompleted;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Support\Install\InstalledPackageManifestDiscovery;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallStepExecutor;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Support\PackageRegistry\CapellPackageLoader;
use Capell\Core\Support\Patching\Patch;
use Capell\Core\Support\Patching\PatchStatus;
use Capell\Core\Tests\Feature\Commands\Fixtures\FakeMigrationFilesystem;
use Capell\Tests\Fixtures\Filament\RuntimePermissionPage;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Process\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Console\Output\BufferedOutput;

function installStepExecutorProcessResult(bool $wasSuccessful, string $output = '', string $errorOutput = ''): ProcessResult
{
    $result = Mockery::mock(ProcessResult::class);
    $result->shouldReceive('successful')->andReturn($wasSuccessful);
    $result->shouldReceive('output')->andReturn($output);
    $result->shouldReceive('errorOutput')->andReturn($errorOutput);

    return $result;
}

function expectInstallStepExecutorNpmProcessCommand(string $command, ProcessResult $result): void
{
    $pendingProcess = Mockery::mock();
    $pathedProcess = Mockery::mock();

    // npm must run in the application, not in the host process directory.
    Process::shouldReceive('path')
        ->with(base_path())
        ->once()
        ->ordered()
        ->andReturn($pathedProcess);

    $pathedProcess->shouldReceive('timeout')
        ->with(300)
        ->once()
        ->ordered()
        ->andReturn($pendingProcess);

    $pendingProcess->shouldReceive('run')
        ->with($command)
        ->once()
        ->ordered()
        ->andReturn($result);
}

function fakeInstallStepExecutorDemoProcess(): void
{
    DemoPackageAction::setProcessFactory(fn (array $command): object => new readonly class($command)
    {
        /** @param array<int, string> $command */
        public function __construct(private array $command) {}

        public function setTimeout(?float $timeout): self
        {
            return $this;
        }

        public function run(?callable $callback = null): int
        {
            $artisanIndex = array_search(base_path('artisan'), $this->command, true);
            assert(is_int($artisanIndex));

            $exitCode = Artisan::call($this->command[$artisanIndex + 1], $this->artisanArguments($artisanIndex + 2));

            if ($callback !== null) {
                $callback('out', Artisan::output());
            }

            return $exitCode;
        }

        public function isSuccessful(): bool
        {
            return true;
        }

        public function getExitCode(): int
        {
            return 0;
        }

        /** @return array<string, mixed> */
        private function artisanArguments(int $argumentOffset): array
        {
            return collect(array_slice($this->command, $argumentOffset))
                ->mapWithKeys(function (string $argument): array {
                    if (! str_starts_with($argument, '--')) {
                        return [];
                    }

                    if (! str_contains($argument, '=')) {
                        return [$argument => true];
                    }

                    [$name, $value] = explode('=', $argument, 2);

                    return [$name => $value];
                })
                ->all();
        }
    });
}

it('rebuilds package manifests during the install cache step', function (array $cachesToClear, array $expectedCaches): void {
    $lines = [];
    $reporter = installStepExecutorReporter($lines);
    $state = new InstallRunState(
        new InstallInputData(
            siteUrl: 'https://example.com',
            packages: [],
            languages: ['en'],
            demoContent: false,
            cachesToClear: $cachesToClear,
            generateSitemap: false,
            generateStaticSite: false,
        ),
        $reporter,
    );

    ClearCachesAction::shouldRun()
        ->once()
        ->withArgs(fn (array $actualCaches, ProgressReporter $actualReporter): bool => $actualCaches === $expectedCaches
            && $actualReporter === $reporter);

    resolve(InstallStepExecutor::class)->execute(InstallPlan::STEP_CLEAR_CACHES, $state);
})->with([
    'no optional cache selection' => [[], ['packages']],
    'specific optional cache selection' => [['views'], ['views', 'packages']],
    'all caches' => [['all'], ['all']],
]);

/** @param array<string, mixed> $additionalCommands */
function bindSuccessfulInstallDoctorCommand(array $additionalCommands = []): FakeProcessFactory
{
    app()->instance(ConsoleKernel::class, new readonly class($additionalCommands) implements ConsoleKernel
    {
        /** @param array<string, mixed> $additionalCommands */
        public function __construct(private array $additionalCommands) {}

        public function bootstrap(): void {}

        public function handle($input, $output = null): int
        {
            return 0;
        }

        public function call($command, array $parameters = [], $outputBuffer = null): int
        {
            return 0;
        }

        public function queue($command, array $parameters = []): PendingDispatch
        {
            throw new RuntimeException('The install flow should not queue commands.');
        }

        public function all(): array
        {
            return [
                'capell:doctor' => ['description' => 'Test doctor'],
                ...$this->additionalCommands,
            ];
        }

        public function output(): string
        {
            return 'Doctor OK';
        }

        public function terminate($input, $status): void {}
    });
    Facade::clearResolvedInstance(ConsoleKernel::class);

    return FakeProcessFactory::bind()->byDefault(output: "Doctor OK\n");
}

/** @param  list<string>  $artisanArguments */
function expectInstallArtisanSubprocess(FakeProcessFactory $processes, int $index, array $artisanArguments, ?int $timeout): void
{
    $process = $processes->processes[$index];

    expect(array_slice($process->command, 1))->toBe(['artisan', ...$artisanArguments])
        ->and($process->command[0])->toBeString()->not->toBe('')
        ->and($process->getWorkingDirectory())->toBeString()->not->toBe('')
        ->and($process->getEnv())->toHaveKey('GIT_CONFIG_COUNT', '3')
        ->and($process->getTimeout())->toEqual($timeout)
        ->and($process->hasRun())->toBeTrue();
}

function installStepExecutorInputData(): InstallInputData
{
    return new InstallInputData(
        siteUrl: 'https://example.com',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
    );
}

function installStepExecutorReporter(array &$lines): ProgressReporter
{
    return new class($lines) implements ProgressReporter
    {
        /**
         * @param  array<int, array{type: string, line: string}>  $lines
         */
        public function __construct(private array &$lines) {}

        public function step(string $label): void
        {
            $this->lines[] = ['type' => 'step', 'line' => $label];
        }

        public function report(string $line): void
        {
            $this->lines[] = ['type' => 'info', 'line' => $line];
        }

        public function error(string $line): void
        {
            $this->lines[] = ['type' => 'error', 'line' => $line];
        }
    };
}

beforeEach(function (): void {
    // Every install step discovers executable App panel providers. Keep these
    // cases in an owned app directory so a prepared workbench cannot load PHP
    // classes that later applications rediscover after this case is torn down.
    // Filament's lazy console commands resolve the application namespace when
    // Artisan enumerates them. Cache the real Testbench namespace before this
    // file deliberately moves app_path() outside its Composer PSR-4 directory.
    app()->getNamespace();

    $this->originalInstallStepAppPath = app_path();
    $this->installStepAppPath = storage_path('framework/testing/install-step-app-' . bin2hex(random_bytes(8)));
    File::ensureDirectoryExists($this->installStepAppPath);
    app()->useAppPath($this->installStepAppPath);

    Facade::clearResolvedInstance(Factory::class);
    DemoPackageAction::resetProcessFactory();
    Process::spy();
});

afterEach(function (): void {
    app()->useAppPath($this->originalInstallStepAppPath);
    File::deleteDirectory($this->installStepAppPath);

    Mockery::close();
    DemoPackageAction::resetProcessFactory();
    Facade::clearResolvedInstance('artisan');
    Facade::clearResolvedInstance(Factory::class);
});

it('fails the install step when npm cannot build frontend resources', function (): void {
    expectInstallStepExecutorNpmProcessCommand('npm install', installStepExecutorProcessResult(true));
    $errorMessage = "Cannot find module '@rollup/rollup-linux-arm64-gnu'.";

    expectInstallStepExecutorNpmProcessCommand(
        'npm run build',
        installStepExecutorProcessResult(false, '', $errorMessage),
    );
    expectInstallStepExecutorNpmProcessCommand(
        'npm install',
        installStepExecutorProcessResult(false, '', $errorMessage),
    );

    $lines = [];
    $state = new InstallRunState(
        installStepExecutorInputData(),
        installStepExecutorReporter($lines),
    );

    expect(fn (): InstallRunState => resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_REBUILD_RESOURCES,
        $state,
    ))->toThrow(RuntimeException::class, 'npm build failed: ' . $errorMessage);

    expect($lines)
        ->toContain(['type' => 'error', 'line' => '⚠ Frontend resources were not rebuilt.'])
        ->toContain(['type' => 'error', 'line' => 'Frontend dependency installation or build failed.']);
});

it('reports successful npm rebuilds through the install step reporter', function (): void {
    expectInstallStepExecutorNpmProcessCommand('npm install', installStepExecutorProcessResult(true));
    expectInstallStepExecutorNpmProcessCommand(
        'npm run build',
        installStepExecutorProcessResult(true),
    );

    $lines = [];
    $state = new InstallRunState(
        installStepExecutorInputData(),
        installStepExecutorReporter($lines),
    );

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_REBUILD_RESOURCES,
        $state,
    );

    expect($lines)
        ->toContain(['type' => 'step', 'line' => 'Rebuilding frontend resources…'])
        ->toContain(['type' => 'info', 'line' => '✓ Frontend resources rebuilt']);
});

it('applies the install url and cache lifecycle around successful step execution', function (): void {
    expectInstallStepExecutorNpmProcessCommand('npm install', installStepExecutorProcessResult(true));
    config(['app.url' => 'https://before-install.test']);

    $cacheClearCount = 0;
    $cacheClearCountDuringStep = null;
    $appUrlDuringStep = null;

    CapellCore::partialMock()
        ->shouldReceive('clearExtensionCache')
        ->twice()
        ->andReturnUsing(function () use (&$cacheClearCount): void {
            $cacheClearCount++;
        });

    $pendingProcess = Mockery::mock();
    $pathedProcess = Mockery::mock();
    Process::shouldReceive('path')
        ->with(base_path())
        ->once()
        ->andReturn($pathedProcess);
    $pathedProcess->shouldReceive('timeout')
        ->with(300)
        ->once()
        ->andReturn($pendingProcess);
    $pendingProcess->shouldReceive('run')
        ->with('npm run build')
        ->once()
        ->andReturnUsing(function () use (&$appUrlDuringStep, &$cacheClearCountDuringStep, &$cacheClearCount): ProcessResult {
            $appUrlDuringStep = config('app.url');
            $cacheClearCountDuringStep = $cacheClearCount;

            return installStepExecutorProcessResult(true);
        });

    $lines = [];
    $state = new InstallRunState(
        new InstallInputData(
            siteUrl: 'https://capell-app.test',
            packages: [],
            languages: ['en'],
            demoContent: false,
            cachesToClear: [],
            generateSitemap: false,
            generateStaticSite: false,
        ),
        installStepExecutorReporter($lines),
    );

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_REBUILD_RESOURCES,
        $state,
    );

    expect($appUrlDuringStep)->toBe('https://capell-app.test')
        ->and($cacheClearCountDuringStep)->toBe(1)
        ->and($cacheClearCount)->toBe(2);
});

it('preserves the step failure when final cache cleanup also fails', function (): void {
    Exceptions::fake();

    $cacheClearCall = 0;
    $cleanupFailure = new RuntimeException('Extension cache cleanup failed.');

    CapellCore::partialMock()
        ->shouldReceive('clearExtensionCache')
        ->twice()
        ->andReturnUsing(function () use (&$cacheClearCall, $cleanupFailure): void {
            $cacheClearCall++;

            throw_if($cacheClearCall === 2, $cleanupFailure);
        });

    $lines = [];
    $state = new InstallRunState(
        installStepExecutorInputData(),
        installStepExecutorReporter($lines),
    );

    expect(fn (): InstallRunState => resolve(InstallStepExecutor::class)->execute(
        'unknown-step',
        $state,
    ))->toThrow(RuntimeException::class, 'Unknown install step: unknown-step');

    Exceptions::assertReported(
        fn (RuntimeException $reported): bool => $reported === $cleanupFailure,
    );
});

it('propagates final cache cleanup failures when the step succeeds', function (): void {
    $cacheClearCall = 0;
    $cleanupFailure = new RuntimeException('Extension cache cleanup failed.');

    CapellCore::partialMock()
        ->shouldReceive('clearExtensionCache')
        ->twice()
        ->andReturnUsing(function () use (&$cacheClearCall, $cleanupFailure): void {
            $cacheClearCall++;

            throw_if($cacheClearCall === 2, $cleanupFailure);
        });

    $lines = [];
    $state = new InstallRunState(
        installStepExecutorInputData(),
        installStepExecutorReporter($lines),
    );

    expect(fn (): InstallRunState => resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_INTEGRATE_ADMIN_PANEL,
        $state,
    ))->toThrow($cleanupFailure);
});

it('fails the install step when the doctor summary finds release-blocking issues', function (): void {
    $processes = FakeProcessFactory::bind()->push(exitCode: 1);

    $lines = [];
    $state = new InstallRunState(
        installStepExecutorInputData(),
        installStepExecutorReporter($lines),
    );

    expect(fn (): InstallRunState => resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_RUN_DOCTOR_SUMMARY,
        $state,
    ))->toThrow(RuntimeException::class, 'Capell health summary failed.');

    expect($lines)
        ->toContain(['type' => 'error', 'line' => '⚠ Capell health summary found issues.'])
        ->toContain(['type' => 'error', 'line' => 'Installation stopped because the required health checks did not pass.'])
        ->and($processes->processes)->toHaveCount(1)
        ->and($processes->processes[0]->command[2] ?? null)->toBe('capell:doctor')
        ->and($processes->processes[0]->getTimeout())->toEqual(120)
        ->and($processes->processes[0]->hasRun())->toBeTrue();
});

it('runs the final doctor summary in a fresh process even when the command is visible in the stale installer process', function (): void {
    $lines = [];
    $state = new InstallRunState(
        installStepExecutorInputData(),
        installStepExecutorReporter($lines),
    );

    app()->instance(ConsoleKernel::class, new class implements ConsoleKernel
    {
        public function bootstrap(): void {}

        public function handle($input, $output = null): int
        {
            return 0;
        }

        public function call($command, array $parameters = [], $outputBuffer = null): int
        {
            throw new RuntimeException('The in-process doctor command should not be called.');
        }

        public function queue($command, array $parameters = []): PendingDispatch
        {
            throw new RuntimeException('The install flow should not queue commands.');
        }

        public function all(): array
        {
            return ['capell:doctor' => new stdClass];
        }

        public function output(): string
        {
            return '';
        }

        public function terminate($input, $status): void {}
    });
    Facade::clearResolvedInstance(ConsoleKernel::class);

    $processes = FakeProcessFactory::bind()->push(output: "Doctor OK\n");

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_RUN_DOCTOR_SUMMARY,
        $state,
    );

    $reportArgument = $processes->processes[0]->command[6] ?? '';
    expect($reportArgument)->toStartWith('--report-json=');
    expectInstallArtisanSubprocess($processes, 0, ['capell:doctor', '--install-summary', '--skip-package-doctors', '--no-interaction', $reportArgument], 120);

    expect($lines)
        ->toContain(['type' => 'step', 'line' => 'Running Capell health summary…'])
        ->toContain(['type' => 'info', 'line' => 'Doctor OK']);
});

it('retains warning totals from the fresh doctor process', function (): void {
    $reportPath = null;
    $processes = FakeProcessFactory::bind()->push(onRun: function ($process) use (&$reportPath): void {
        $argument = collect($process->command)->first(fn (string $value): bool => str_starts_with($value, '--report-json='));
        $reportPath = substr($argument, strlen('--report-json='));
        expect(fileperms($reportPath) & 0777)->toBe(0600);
        file_put_contents($reportPath, json_encode(['checks' => [
            ['passed' => true, 'severity' => 'warning', 'message' => '198 manifest contract warning(s).', 'evidence' => ['warning_count' => 198]],
        ]], JSON_THROW_ON_ERROR));
    });
    $lines = [];
    $state = new InstallRunState(installStepExecutorInputData(), installStepExecutorReporter($lines));

    resolve(InstallStepExecutor::class)->execute(InstallPlan::STEP_RUN_DOCTOR_SUMMARY, $state);

    expect($state->doctorWarnings)->toBe([['message' => '198 manifest contract warning(s).', 'count' => 198]])
        ->and(file_exists($reportPath))->toBeFalse()
        ->and($processes->processes)->toHaveCount(1);
});

it('retains a warning outcome from the fresh doctor process as one warning', function (): void {
    $processes = FakeProcessFactory::bind()->push(onRun: function ($process): void {
        $argument = collect($process->command)->first(fn (string $value): bool => str_starts_with($value, '--report-json='));
        file_put_contents(substr($argument, strlen('--report-json=')), json_encode(['checks' => [
            ['passed' => false, 'severity' => 'warning', 'outcome' => 'warning', 'message' => 'Composer was not found.', 'evidence' => []],
            ['passed' => true, 'severity' => 'critical', 'outcome' => 'passed', 'message' => 'Fine.', 'evidence' => []],
        ]], JSON_THROW_ON_ERROR));
    });
    $lines = [];
    $state = new InstallRunState(installStepExecutorInputData(), installStepExecutorReporter($lines));

    resolve(InstallStepExecutor::class)->execute(InstallPlan::STEP_RUN_DOCTOR_SUMMARY, $state);

    expect($state->doctorWarnings)->toBe([['message' => 'Composer was not found.', 'count' => 1]])
        ->and($processes->processes)->toHaveCount(1);
});

it('reloads package runtime providers before final install permission sync', function (): void {
    $events = [];

    bindSuccessfulInstallDoctorCommand();

    app()->register(FilamentServiceProvider::class);
    app()->register(FilamentShieldServiceProvider::class);

    $panel = Panel::make()->id('admin')->path('admin')->default();
    Filament::registerPanel($panel);
    resolve(PanelRegistry::class)->defaultPanel = $panel;

    app()->instance(CapellPackageLoader::class, new class($events)
    {
        /**
         * @param  array<int, string>  $events
         */
        public function __construct(private array &$events) {}

        public function loadProviders(): void
        {
            $this->events[] = 'runtime-providers-reloaded';

            CapellAdmin::contributeToAdminSurface(
                AdminSurfaceContributionData::page(RuntimePermissionPage::class),
            );
        }
    });
    app()->instance(AdminPermissionSynchronizer::class, new class($events) implements AdminPermissionSynchronizer
    {
        /** @param array<int, string> $events */
        public function __construct(private array &$events) {}

        public function hasBootedPanel(): bool
        {
            return true;
        }

        public function syncForInstall(): void
        {
            $this->events[] = 'runtime-providers-reloaded';
            CapellAdmin::contributeToAdminSurface(
                AdminSurfaceContributionData::page(RuntimePermissionPage::class),
            );
            SyncCapellPermissionsAction::run(PermissionSyncMode::Install);
        }
    });

    $lines = [];
    $state = new InstallRunState(
        new InstallInputData(
            siteUrl: 'https://example.com',
            packages: ['capell-app/admin'],
            languages: ['en'],
            demoContent: false,
            cachesToClear: [],
            generateSitemap: false,
            generateStaticSite: false,
        ),
        installStepExecutorReporter($lines),
    );

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_RUN_DOCTOR_SUMMARY,
        $state,
    );

    $permissionName = 'View:' . class_basename(RuntimePermissionPage::class);

    expect($events)->toBe(['runtime-providers-reloaded'])
        ->and(Permission::query()->where('name', $permissionName)->exists())->toBeTrue()
        ->and(Role::findByName('super_admin', 'web')->hasPermissionTo($permissionName, 'web'))->toBeTrue();
});

it('syncs admin permissions in a fresh process when no default Filament panel is booted', function (): void {
    app()->register(FilamentServiceProvider::class);
    app()->register(FilamentShieldServiceProvider::class);

    $synchronizer = Mockery::mock(AdminPermissionSynchronizer::class);
    $synchronizer->shouldReceive('hasBootedPanel')->once()->andReturnFalse();
    $synchronizer->shouldNotReceive('syncForInstall');
    app()->instance(AdminPermissionSynchronizer::class, $synchronizer);

    // Simulate a fresh skeleton install: the AdminPanelProvider was created on
    // disk during this process and never booted, so Filament has no default panel.
    resolve(PanelRegistry::class)->defaultPanel = null;

    // Composer installed Admin after this Artisan application started, so the
    // command is intentionally absent here and only visible to a fresh process.
    bindSuccessfulInstallDoctorCommand();

    $processes = FakeProcessFactory::bind()
        ->push(output: 'Capell admin permissions synced.')
        ->push(output: 'Doctor OK');

    $lines = [];
    $state = new InstallRunState(
        new InstallInputData(
            siteUrl: 'https://example.com',
            packages: ['capell-app/admin'],
            languages: ['en'],
            demoContent: false,
            cachesToClear: [],
            generateSitemap: false,
            generateStaticSite: false,
        ),
        installStepExecutorReporter($lines),
    );

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_RUN_DOCTOR_SUMMARY,
        $state,
    );

    expect(collect($lines)->contains(fn (array $line): bool => $line['line'] === '✓ Admin permissions synced'))->toBeTrue()
        ->and($processes->processes)->toHaveCount(2)
        ->and($processes->processes[1]->command)->toContain('capell:doctor')
        ->and($processes->processes[1]->getTimeout())->toEqual(120);
    expectInstallArtisanSubprocess($processes, 0, ['capell:admin-sync-permissions', '--mode=install', '--no-interaction'], null);
});

it('reports welcome route permission failures without failing the install step', function (): void {
    $sandboxPath = storage_path('framework/testing/install-step-welcome-route-' . uniqid());
    $routesPath = $sandboxPath . '/routes/web.php';
    $envPath = $sandboxPath . '/.env';

    File::ensureDirectoryExists(dirname($routesPath));
    File::put($routesPath, <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => view('welcome'));
PHP);
    File::ensureDirectoryExists($envPath);

    config([
        'capell.install.welcome_routes_web_path' => $routesPath,
        'capell.install.welcome_env_path' => $envPath,
    ]);

    try {
        $lines = [];
        $state = new InstallRunState(
            installStepExecutorInputData(),
            installStepExecutorReporter($lines),
        );

        expect(fn (): InstallRunState => resolve(InstallStepExecutor::class)->execute(
            InstallPlan::STEP_INSTALL_WELCOME_ROUTE,
            $state,
        ))->not()->toThrow(RuntimeException::class);

        expect($lines)
            ->toContain(['type' => 'error', 'line' => '⚠ Existing home route was not removed automatically.'])
            ->toContain(['type' => 'error', 'line' => 'Manual changes are required for .env or routes/web.php after install.']);
    } finally {
        File::deleteDirectory($sandboxPath);
        config([
            'capell.install.welcome_routes_web_path' => null,
            'capell.install.welcome_env_path' => null,
        ]);
    }
});

it('reports successful welcome route installation outcomes', function (): void {
    $sandboxPath = storage_path('framework/testing/install-step-welcome-route-success-' . uniqid());
    $routesPath = $sandboxPath . '/routes/web.php';
    $envPath = $sandboxPath . '/.env';

    File::ensureDirectoryExists(dirname($routesPath));
    File::put($routesPath, <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

Route::get('/', fn () => view('welcome'));
PHP);
    File::put($envPath, "APP_NAME=Capell\n");

    config([
        'capell.install.welcome_routes_web_path' => $routesPath,
        'capell.install.welcome_env_path' => $envPath,
    ]);

    try {
        $lines = [];
        $state = new InstallRunState(
            installStepExecutorInputData(),
            installStepExecutorReporter($lines),
        );

        resolve(InstallStepExecutor::class)->execute(
            InstallPlan::STEP_INSTALL_WELCOME_ROUTE,
            $state,
        );

        expect($lines)
            ->toContain(['type' => 'step', 'line' => 'Removing existing home route…'])
            ->toContain(['type' => 'info', 'line' => '✓ Existing home route removed']);

        $lines = [];

        resolve(InstallStepExecutor::class)->execute(
            InstallPlan::STEP_INSTALL_WELCOME_ROUTE,
            new InstallRunState(installStepExecutorInputData(), installStepExecutorReporter($lines)),
        );

        expect($lines)
            ->toContain(['type' => 'info', 'line' => '✓ No removable home route found; skipped']);
    } finally {
        File::deleteDirectory($sandboxPath);
        config([
            'capell.install.welcome_routes_web_path' => null,
            'capell.install.welcome_env_path' => null,
        ]);
    }
});

it('executes selected package lifecycle steps with resolved installer context', function (): void {
    $calls = [];
    $commandSignature = '{--url=} {--user=} {--theme=} {--skip-panel-integration}';

    Artisan::command('codex:lifecycle-install ' . $commandSignature, function () use (&$calls): int {
        $calls[] = ['install', $this->option('url'), $this->option('user'), $this->option('theme'), $this->option('skip-panel-integration')];
        $this->line('install command ran');

        return 0;
    });
    Artisan::command('codex:lifecycle-setup ' . $commandSignature, function () use (&$calls): int {
        $calls[] = ['setup', $this->option('url'), $this->option('user'), $this->option('theme'), $this->option('skip-panel-integration')];
        $this->line('setup command ran');

        return 0;
    });
    Artisan::command('codex:lifecycle-demo ' . $commandSignature, function () use (&$calls): int {
        $calls[] = ['demo', $this->option('url'), $this->option('user'), $this->option('theme'), $this->option('skip-panel-integration')];
        $this->line('demo command ran');

        return 0;
    });
    Artisan::command('codex:lifecycle-after ' . $commandSignature, function () use (&$calls): int {
        $calls[] = ['after', $this->option('url'), $this->option('user'), $this->option('theme'), $this->option('skip-panel-integration')];
        $this->line('after command ran');

        return 0;
    });

    fakeInstallStepExecutorDemoProcess();

    CapellCore::registerManifestPackage(CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/lifecycle-package',
        overrides: [
            'commands' => [
                'install' => 'codex:lifecycle-install',
                'installParams' => ['url', 'user', 'theme', 'skip-panel-integration'],
                'setup' => 'codex:lifecycle-setup',
                'setupParams' => ['url', 'user', 'theme', 'skip-panel-integration'],
                'demo' => 'codex:lifecycle-demo',
                'demoParams' => ['url', 'user', 'theme', 'skip-panel-integration'],
                'afterInstall' => 'codex:lifecycle-after',
                'afterInstallParams' => ['url', 'user', 'theme', 'skip-panel-integration'],
            ],
        ],
    )));

    $user = User::factory()->createOne();
    $lines = [];
    $state = new InstallRunState(
        new InstallInputData(
            siteUrl: 'https://example.com',
            packages: ['vendor/lifecycle-package'],
            languages: ['en'],
            demoContent: true,
            cachesToClear: [],
            generateSitemap: false,
            generateStaticSite: false,
            seedDefaultData: true,
            integrateAdminPanel: false,
            selectedThemeKey: 'editorial',
        ),
        installStepExecutorReporter($lines),
        (int) $user->getKey(),
    );

    $executor = resolve(InstallStepExecutor::class);
    $executor->execute(InstallPlan::packageInstallStepKey('vendor/lifecycle-package'), $state);
    $executor->execute(InstallPlan::packageSetupStepKey('vendor/lifecycle-package'), $state);
    $executor->execute(InstallPlan::packageDemoStepKey('vendor/lifecycle-package'), $state);
    $executor->execute(InstallPlan::packageAfterInstallStepKey('vendor/lifecycle-package'), $state);

    expect($calls)->toBe([
        ['install', 'https://example.com', (string) $user->getKey(), 'editorial', true],
        ['setup', 'https://example.com', (string) $user->getKey(), 'editorial', true],
        ['demo', 'https://example.com', (string) $user->getKey(), 'editorial', true],
        ['after', 'https://example.com', (string) $user->getKey(), 'editorial', true],
    ])
        ->and($lines)->toContain(['type' => 'step', 'line' => 'Installing vendor/lifecycle-package…'])
        ->and($lines)->toContain(['type' => 'step', 'line' => 'Setting up vendor/lifecycle-package…'])
        ->and($lines)->toContain(['type' => 'step', 'line' => 'Demo content for vendor/lifecycle-package…'])
        ->and($lines)->toContain(['type' => 'step', 'line' => 'Post-install vendor/lifecycle-package…']);
});

it('runs the database seeder with force when the seed database step executes', function (): void {
    $kernel = Mockery::mock(ConsoleKernel::class);
    $kernel->shouldReceive('call')
        ->once()
        ->with('db:seed', ['--force' => true])
        ->andReturn(0);
    $kernel->shouldReceive('output')
        ->once()
        ->andReturn('Database\\Seeders\\DatabaseSeeder completed.');
    app()->instance(ConsoleKernel::class, $kernel);
    Facade::clearResolvedInstance('artisan');

    $lines = [];
    $state = new InstallRunState(
        installStepExecutorInputData(),
        installStepExecutorReporter($lines),
    );

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_SEED_DATABASE,
        $state,
    );

    expect($lines)
        ->toContain(['type' => 'step', 'line' => 'Seeding database…'])
        ->toContain(['type' => 'info', 'line' => 'Database\\Seeders\\DatabaseSeeder completed.'])
        ->toContain(['type' => 'info', 'line' => '✓ Database seeded']);
});

it('integrates the admin panel with resolved configurators and feature flags', function (): void {
    $kernel = Mockery::mock(ConsoleKernel::class);
    $kernel->shouldReceive('all')->once()->andReturn(['capell:admin-setup' => true]);
    $kernel->shouldReceive('call')
        ->once()
        ->with('capell:admin-setup', [
            '--integration-only' => true,
            '--panel' => 'admin',
            '--configurators' => 'resources/views=App\\Admin\\Schemas,resources/widgets=App\\Admin\\Widgets',
            '--no-colors' => false,
            '--no-widgets' => true,
            '--no-navigation' => false,
            '--force' => true,
        ], Mockery::type(BufferedOutput::class))
        ->andReturnUsing(function (string $command, array $arguments, BufferedOutput $output): int {
            $output->writeln('Admin panel integrated.');

            return 0;
        });
    app()->instance(ConsoleKernel::class, $kernel);
    Facade::clearResolvedInstance('artisan');

    $lines = [];
    $state = new InstallRunState(
        new InstallInputData(
            siteUrl: 'https://example.com',
            packages: ['capell-app/admin'],
            languages: ['en'],
            demoContent: false,
            cachesToClear: [],
            generateSitemap: false,
            generateStaticSite: false,
            seedDefaultData: false,
            integrateAdminPanel: true,
            adminPanel: 'admin',
            adminDiscoverSchemas: [
                ['in' => 'resources/views', 'for' => 'App\\Admin\\Schemas'],
                ['in' => 'resources/widgets', 'for' => 'App\\Admin\\Widgets'],
            ],
            adminAddColors: true,
            adminAddWidgets: false,
            adminAddNavigation: true,
        ),
        installStepExecutorReporter($lines),
    );

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_INTEGRATE_ADMIN_PANEL,
        $state,
    );

    expect($lines)
        ->toContain(['type' => 'step', 'line' => 'Integrating Capell Admin with Filament panel…'])
        ->toContain(['type' => 'info', 'line' => 'Admin panel integrated.']);
});

it('routes install admin integration through the shared helper and retains failure output', function (): void {
    $spy = bindFakeAction(CallArtisanCommandAction::class, new ArtisanCommandResultData(23, 'Admin integration failed.'));
    $lines = [];
    $state = new InstallRunState(new InstallInputData(
        siteUrl: 'https://example.test',
        packages: ['capell-app/admin'],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        seedDefaultData: false,
        integrateAdminPanel: true,
    ), installStepExecutorReporter($lines));

    expect(fn (): InstallRunState => resolve(InstallStepExecutor::class)->execute(InstallPlan::STEP_INTEGRATE_ADMIN_PANEL, $state))
        ->toThrow(RuntimeException::class, "Command 'capell:admin-setup' failed with exit code 23.");

    expect($spy->args[0])->toBe('capell:admin-setup')
        ->and($spy->args[1]['--integration-only'])->toBeTrue()
        ->and($spy->args[1]['--force'])->toBeTrue()
        ->and($lines)->toContain(['type' => 'info', 'line' => 'Admin integration failed.']);
});

it('reports completion and rejects unknown install steps clearly', function (): void {
    Event::fake([CapellInstallationCompleted::class]);

    $lines = [];
    $state = new InstallRunState(
        installStepExecutorInputData(),
        installStepExecutorReporter($lines),
    );

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::STEP_MARK_CORE_INSTALLED,
        $state,
    );

    expect($lines)->toContain(['type' => 'info', 'line' => '✓ Installation complete!'])
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/core')->value('status'))
        ->toBe(ExtensionStatusEnum::Enabled);

    Event::assertDispatched(CapellInstallationCompleted::class);

    expect(fn (): InstallRunState => resolve(InstallStepExecutor::class)->execute('unknown-step', $state))
        ->toThrow(RuntimeException::class, 'Unknown install step: unknown-step');
});

it('publishes migrations for trusted core packages during install', function (): void {
    $fakeFilesystem = new FakeMigrationFilesystem;
    app()->instance(MigrationFilesystemInterface::class, $fakeFilesystem);

    $packagePath = base_path('tests/fixtures/core-marketplace-package-with-migrations');
    $migrationDirectory = $packagePath . '/database/migrations';
    $corePackagePath = base_path('tests/fixtures/core-package-with-migrations');
    $coreMigrationDirectory = $corePackagePath . '/database/migrations';
    $installCommandPackagePath = base_path('tests/fixtures/install-command-package-with-migrations');
    $installCommandMigrationDirectory = $installCommandPackagePath . '/database/migrations';

    File::ensureDirectoryExists($migrationDirectory);
    File::ensureDirectoryExists($coreMigrationDirectory);
    File::ensureDirectoryExists($installCommandMigrationDirectory);
    File::put(
        $migrationDirectory . '/2026_05_10_190837_01_create_marketplace_instances_table.php',
        File::get(dirname(__DIR__, 5) . '/packages/marketplace/database/migrations/2026_05_10_190837_01_create_marketplace_instances_table.php'),
    );
    File::put($coreMigrationDirectory . '/2026_05_10_190832_02_create_languages_table.php', '<?php declare(strict_types=1);');
    File::put($installCommandMigrationDirectory . '/create_install_command_records_table.php', '<?php declare(strict_types=1);');

    CapellCore::registerPackage('capell-app/marketplace', path: $packagePath);
    CapellCore::registerPackage('capell-app/capell', path: $corePackagePath);
    CapellCore::registerPackage('capell-app/install-command-package', path: $installCommandPackagePath, installCommand: 'capell:install-command-package-install');

    $publishManifestPath = storage_path('app/capell/migration-publish-manifest.json');
    File::delete($publishManifestPath);

    try {
        $lines = [];
        $state = new InstallRunState(
            installStepExecutorInputData(),
            installStepExecutorReporter($lines),
        );

        resolve(InstallStepExecutor::class)->execute(
            InstallPlan::STEP_PUBLISH_PACKAGE_MIGRATIONS,
            $state,
        );

        expect(collect($fakeFilesystem->calls)->contains(
            fn (array $call): bool => $call[0] === 'copy'
                && str_ends_with((string) $call[1], 'create_marketplace_instances_table.php'),
        ))->toBeTrue()
            ->and(collect($fakeFilesystem->calls)->contains(
                fn (array $call): bool => $call[0] === 'copy'
                    && str_ends_with((string) $call[1], 'create_languages_table.php'),
            ))->toBeFalse()
            ->and(collect($fakeFilesystem->calls)->contains(
                fn (array $call): bool => $call[0] === 'copy'
                    && str_ends_with((string) $call[1], 'create_install_command_records_table.php'),
            ))->toBeFalse();
    } finally {
        File::delete($publishManifestPath);
        File::deleteDirectory($packagePath);
        File::deleteDirectory($corePackagePath);
        File::deleteDirectory($installCommandPackagePath);
    }
});

it('publishes selected package migrations in dependency order when their display order conflicts', function (): void {
    $fakeFilesystem = new FakeMigrationFilesystem;
    app()->instance(MigrationFilesystemInterface::class, $fakeFilesystem);

    $aiOrchestratorPath = base_path('tests/fixtures/ai-orchestrator-package-with-migrations');
    $seoSuitePath = base_path('tests/fixtures/seo-suite-package-with-migrations');
    $publishManifestPath = storage_path('app/capell/migration-publish-manifest.json');

    File::ensureDirectoryExists($aiOrchestratorPath . '/database/migrations');
    File::ensureDirectoryExists($seoSuitePath . '/database/migrations');
    File::put($aiOrchestratorPath . '/database/migrations/2026_08_17_000000_create_ai_orchestrator_records_table.php', '<?php declare(strict_types=1);');
    File::put($seoSuitePath . '/database/migrations/2026_08_17_000001_create_seo_suite_records_table.php', '<?php declare(strict_types=1);');

    CapellCore::registerPackage('vendor/ai-orchestrator', path: $aiOrchestratorPath);
    CapellCore::registerPackage('vendor/seo-suite', path: $seoSuitePath);

    CapellCore::getPackage('vendor/ai-orchestrator')->sort = 20;
    CapellCore::getPackage('vendor/seo-suite')->requirements = ['vendor/ai-orchestrator'];
    CapellCore::getPackage('vendor/seo-suite')->sort = 10;

    File::delete($publishManifestPath);

    try {
        $lines = [];
        $state = new InstallRunState(
            new InstallInputData(
                siteUrl: 'https://example.com',
                packages: ['vendor/seo-suite'],
                languages: ['en'],
                demoContent: false,
                cachesToClear: [],
                generateSitemap: false,
                generateStaticSite: false,
            ),
            installStepExecutorReporter($lines),
        );

        resolve(InstallStepExecutor::class)->execute(
            InstallPlan::STEP_PUBLISH_PACKAGE_MIGRATIONS,
            $state,
        );

        $copiedMigrationNames = collect($fakeFilesystem->calls)
            ->filter(fn (array $call): bool => $call[0] === 'copy')
            ->map(fn (array $call): string => basename((string) $call[1]))
            ->filter(fn (string $migrationName): bool => str_contains($migrationName, 'ai_orchestrator')
                || str_contains($migrationName, 'seo_suite'))
            ->values()
            ->all();

        expect($copiedMigrationNames)->toBe([
            '2026_08_17_000000_create_ai_orchestrator_records_table.php',
            '2026_08_17_000001_create_seo_suite_records_table.php',
        ]);
    } finally {
        File::delete($publishManifestPath);
        File::deleteDirectory($aiOrchestratorPath);
        File::deleteDirectory($seoSuitePath);
    }
});

it('refreshes selected package metadata before package install without a developer tooling step', function (): void {
    $packageName = 'capell-app/agent-bridge';
    $installedPath = base_path('vendor/capell-app/agent-bridge');

    CapellCore::registerPackage($packageName, path: base_path('.composer-install-pending/agent-bridge'));

    $lines = [];
    $user = User::factory()->createOne();
    $state = new InstallRunState(
        new InstallInputData(
            siteUrl: 'https://example.com',
            packages: [$packageName],
            languages: ['en'],
            demoContent: false,
            cachesToClear: [],
            generateSitemap: false,
            generateStaticSite: false,
            seedDefaultData: false,
        ),
        installStepExecutorReporter($lines),
        (int) $user->getKey(),
    );

    $preInstallPackage = $state->selectedPackages()->get($packageName);

    expect(array_column(InstallPlan::build($state->inputData), 'key'))
        ->not->toContain(InstallPlan::STEP_INSTALL_DEVELOPER_TOOLING);

    $installedManifest = CapellManifestData::fromArray(
        capellManifestV3Array(
            name: $packageName,
            overrides: [
                'database' => [
                    'migrations' => true,
                    'settings' => false,
                    'requiredTables' => [],
                ],
            ],
        ),
        installPath: $installedPath,
    );
    $manifestDiscovery = Mockery::mock(InstalledPackageManifestDiscovery::class);
    $manifestDiscovery->shouldReceive('discover')
        ->once()
        ->andReturn([$packageName => $installedManifest]);
    app()->instance(InstalledPackageManifestDiscovery::class, $manifestDiscovery);

    $installPackage = Mockery::mock(InstallPackageAction::class);
    $installPackage->shouldReceive('handle')
        ->once()
        ->withArgs(fn (PackageData $package): bool => $package->path === $installedPath
            && $package->declaresSchemaMigrations());
    app()->instance(InstallPackageAction::class, $installPackage);

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::packageInstallStepKey($packageName),
        $state,
    );

    $installedPackage = $state->selectedPackages()->get($packageName);
    if (! $installedPackage instanceof PackageData) {
        throw new UnexpectedValueException(sprintf('Installed package metadata was not refreshed for %s.', $packageName));
    }

    expect($preInstallPackage)->toBeInstanceOf(PackageData::class)
        ->and($installedPackage)->not->toBe($preInstallPackage)
        ->and($installedPackage->path)->toBe($installedPath)
        ->and($installedPackage->declaresSchemaMigrations())->toBeTrue();
});

it('does not refresh package metadata again when the run state already reports it refreshed', function (): void {
    $packageName = 'capell-app/agent-bridge';
    $installedPath = base_path('vendor/capell-app/agent-bridge');

    CapellCore::registerPackage($packageName, path: base_path('.composer-install-pending/agent-bridge'));

    $lines = [];
    $user = User::factory()->createOne();
    $state = new InstallRunState(
        new InstallInputData(
            siteUrl: 'https://example.com',
            packages: [$packageName],
            languages: ['en'],
            demoContent: false,
            cachesToClear: [],
            generateSitemap: false,
            generateStaticSite: false,
            seedDefaultData: false,
        ),
        installStepExecutorReporter($lines),
        (int) $user->getKey(),
        packageMetadataRefreshed: true,
    );

    $manifestDiscovery = Mockery::mock(InstalledPackageManifestDiscovery::class);
    $manifestDiscovery->shouldNotReceive('discover');

    app()->instance(InstalledPackageManifestDiscovery::class, $manifestDiscovery);

    $installPackage = Mockery::mock(InstallPackageAction::class);
    $installPackage->shouldReceive('handle')->once();
    app()->instance(InstallPackageAction::class, $installPackage);

    resolve(InstallStepExecutor::class)->execute(
        InstallPlan::packageInstallStepKey($packageName),
        $state,
    );

    $packageAfterExecute = $state->selectedPackages()->get($packageName);
    if (! $packageAfterExecute instanceof PackageData) {
        throw new UnexpectedValueException(sprintf('Package metadata was unexpectedly missing for %s.', $packageName));
    }

    expect($state->packageMetadataIsRefreshed())->toBeTrue()
        ->and($packageAfterExecute->path)->not->toBe($installedPath);
});

it('refreshes newly downloaded manifests even when an earlier download already refreshed metadata', function (): void {
    $packageName = 'vendor/newly-downloaded';
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(name: $packageName), installPath: base_path('vendor/vendor/newly-downloaded'));
    $discovery = Mockery::mock(InstalledPackageManifestDiscovery::class);
    $discovery->shouldReceive('discover')->once()->andReturn([$packageName => $manifest]);
    app()->instance(InstalledPackageManifestDiscovery::class, $discovery);
    RequireExtraPackagesAction::mock()->shouldReceive('handle')->with([$packageName], Mockery::type(ProgressReporter::class))->once();
    $lines = [];
    $state = new InstallRunState(installStepExecutorInputData(), installStepExecutorReporter($lines), packageMetadataRefreshed: true);

    resolve(InstallStepExecutor::class)->execute(InstallPlan::packageRequireStepKey($packageName), $state);

    expect(CapellCore::getPackage($packageName)->path)->toBe($manifest->installPath)
        ->and($state->packageMetadataIsRefreshed())->toBeTrue();
});

it('records the step an install stopped at with the command that resumes it', function (): void {
    InstallRunState::clearStoppedStep();
    expectInstallStepExecutorNpmProcessCommand('npm install', installStepExecutorProcessResult(true));
    $errorMessage = "Cannot find module '@rollup/rollup-linux-arm64-gnu'.";
    expectInstallStepExecutorNpmProcessCommand('npm run build', installStepExecutorProcessResult(false, '', $errorMessage));
    expectInstallStepExecutorNpmProcessCommand('npm install', installStepExecutorProcessResult(false, '', $errorMessage));
    $lines = [];
    $state = new InstallRunState(installStepExecutorInputData(), installStepExecutorReporter($lines));

    expect(fn (): InstallRunState => resolve(InstallStepExecutor::class)->execute(InstallPlan::STEP_REBUILD_RESOURCES, $state))
        ->toThrow(RuntimeException::class);

    $stopped = InstallRunState::stoppedStep();

    expect($stopped?->key)->toBe(InstallPlan::STEP_REBUILD_RESOURCES)
        ->and($stopped?->label)->not->toBe('')
        ->and($stopped?->resumeCommand)->toStartWith('php artisan capell:install --no-interaction')
        ->and($stopped?->resumeCommand)->toContain("--url='https://example.com'");

    InstallRunState::clearStoppedStep();
});

it('gives every page the install seeded its first version, so its history is not empty', function (): void {
    // Catches: demo and default pages listed as changed on the dashboard while their Version history says "No saved versions yet".
    $language = Language::factory()->english()->createOne();
    $site = Site::factory()->language($language)->withTranslations($language)->createOne();
    CreateDefaultPagesAction::run($site->refresh(), $site->languages);
    $home = Page::query()->where('site_id', $site->getKey())->orderBy('id')->firstOrFail();

    expect(PageRevision::query()->where('page_uuid', $home->uuid)->count())->toBe(0);

    $lines = [];
    resolve(InstallStepExecutor::class)->execute(InstallPlan::STEP_MARK_CORE_INSTALLED, new InstallRunState(installStepExecutorInputData(), installStepExecutorReporter($lines)));

    $revisions = PageRevision::query()->where('page_uuid', $home->uuid)->get();

    expect($revisions)->toHaveCount(1)
        ->and($revisions->first()?->versionSource())->toBe(PageVersionSource::Import)
        ->and(Page::query()->where('site_id', $site->getKey())->whereNotIn('uuid', PageRevision::query()->select('page_uuid'))->count())->toBe(0);
});

it('forgets a stopped step once the core lifecycle is marked installed', function (): void {
    InstallRunState::recordStoppedStep(new InstallStoppedStepData('run-migrations-mid', 'Run migrations', 'php artisan capell:install --no-interaction'));
    $lines = [];
    $state = new InstallRunState(installStepExecutorInputData(), installStepExecutorReporter($lines));

    resolve(InstallStepExecutor::class)->execute(InstallPlan::STEP_MARK_CORE_INSTALLED, $state);

    expect(InstallRunState::stoppedStep())->toBeNull();
});

it('applies required application patches before preparing an install with preinstalled packages', function (): void {
    $input = installStepExecutorInputData();
    $lines = [];
    $reporter = installStepExecutorReporter($lines);

    $environment = bindFakeAction(PrepareEnvironmentAction::class);
    $patch = Mockery::mock(Patch::class);
    $patch->shouldReceive('probe')->andReturn(PatchStatus::Applicable);
    $patch->shouldReceive('label')->andReturn('Required application patch');
    $patch->shouldReceive('apply')->once()->andReturnUsing(function () use ($environment): void {
        expect($environment->called)->toBeFalse();
    });
    resolve(InstallPatchRegistry::class)->register(static fn (): Patch => $patch, key: 'test.required-install-patch');

    resolve(InstallStepExecutor::class)->execute(InstallPlan::STEP_PREPARE_ENVIRONMENT, new InstallRunState($input, $reporter));

    expect($environment->called)->toBeTrue();
});
