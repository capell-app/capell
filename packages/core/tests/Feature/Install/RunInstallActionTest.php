<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\PublishVendorMigrationsAction;
use Capell\Core\Actions\Install\RunInstallAction;
use Capell\Core\Actions\Install\RunInstallStepAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\InstallInputData;
use Capell\Core\Data\NewUserData;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Language;
use Capell\Core\Support\Install\InstallPlan;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\InstallStepExecutor;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Tests\Feature\Commands\Fixtures\FakeMigrationFilesystem;
use Capell\Core\Tests\Feature\Commands\Fixtures\TestInstallCommand;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process as SymfonyProcess;

require_once dirname(__DIR__, 5) . '/tests/Support/InstallFilesystemLock.php';

/**
 * PublishVendorMigrationsAction guards against silent vendor:publish failures by
 * verifying a `create_permission_tables` migration file exists. These tests mock
 * the console kernel so vendor:publish is a no-op — drop a stub in its place,
 * and remove it again on teardown so unrelated suites don't see a phantom
 * pending migration on disk.
 */
function stubPermissionMigration(): string
{
    $path = database_path('migrations/2025_01_01_000000_create_permission_tables.php');

    File::ensureDirectoryExists(dirname($path));
    File::put(
        $path,
        "<?php\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void {}\n    public function down(): void {}\n};\n",
    );

    return $path;
}

// Keep this class distinct from the host bootstrap provider: PHP retains loaded
// fixture classes after their files are removed, and later apps rediscover them.
function writeRunInstallTestPanelProvider(): void
{
    $path = app_path('Providers/Filament/RunInstallTestPanelProvider.php');

    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use Filament\Panel;
use Filament\PanelProvider;

class RunInstallTestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel->default()->id('admin');
    }
}
PHP);
}

function bindRunInstallTestConsoleKernel(array $commands = ['capell:doctor' => true]): MockInterface
{
    // The install flow runs commands registered in the running application
    // in process, so the mocked kernel must still list the real commands.
    $commands = [...resolve(ConsoleKernel::class)->all(), ...$commands];
    $kernel = Mockery::mock(ConsoleKernel::class);
    $kernel->shouldReceive('all')->zeroOrMoreTimes()->andReturn($commands)->byDefault();
    $kernel->shouldReceive('call')->zeroOrMoreTimes()->andReturn(0)->byDefault();
    $kernel->shouldReceive('output')->zeroOrMoreTimes()->andReturn('')->byDefault();
    $kernel->shouldReceive('registerCommand')->zeroOrMoreTimes()->byDefault();
    app()->instance(ConsoleKernel::class, $kernel);
    Artisan::clearResolvedInstances();

    $process = Mockery::mock(SymfonyProcess::class);
    $process->shouldReceive('setTimeout')->withArgs(fn (?int $timeout): bool => in_array($timeout, [null, 120], true))->andReturnSelf();
    $process->shouldReceive('run')->andReturn(0);
    $process->shouldReceive('isSuccessful')->andReturnTrue();
    $process->shouldReceive('getExitCode')->andReturn(0);
    // Satisfies PackageLifecycleRunner's command list probe: report
    // both fresh-process commands as present so the probe never short-circuits
    // execution with a "does not exist" error.
    $process->shouldReceive('getOutput')->andReturn('{"commands":[{"name":"capell:admin-install"},{"name":"capell:doctor"}]}');

    $factory = Mockery::mock(ProcessFactoryInterface::class);
    $factory->shouldReceive('make')
        ->withArgs(fn (array $command): bool => in_array($command[2] ?? null, ['capell:admin-install', 'capell:doctor', 'list'], true))
        ->andReturn($process);
    app()->instance(ProcessFactoryInterface::class, $factory);

    return $kernel;
}

/** @return array<string, array{contents: string, permissions: int}> */
function snapshotRunInstallPublishedMigrations(): array
{
    $directory = database_path('migrations');
    if (! File::isDirectory($directory)) {
        return [];
    }

    $snapshot = [];
    foreach (File::allFiles($directory, true) as $file) {
        $snapshot[$file->getRelativePathname()] = ['contents' => File::get($file->getPathname()), 'permissions' => $file->getPerms() & 0777];
    }

    ksort($snapshot);

    return $snapshot;
}

/** @param array<string, array{contents: string, permissions: int}> $snapshot */
function restoreRunInstallPublishedMigrations(array $snapshot): void
{
    foreach (snapshotRunInstallPublishedMigrations() as $relativePath => $file) {
        if (! array_key_exists($relativePath, $snapshot)) {
            File::delete(database_path('migrations/' . $relativePath));
        }
    }

    foreach ($snapshot as $relativePath => $file) {
        $path = database_path('migrations/' . $relativePath);
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $file['contents']);
        File::chmod($path, $file['permissions']);
    }
}

beforeEach(function (): void {
    $this->workspace = new OwnedApplicationPaths(app());
    acquireCapellInstallFilesystemLock();
    $this->publishedMigrationSnapshot = snapshotRunInstallPublishedMigrations();
});

afterEach(function (): void {
    // Real install publishes canonical vendor stubs despite the migration-editor fake.
    // Restore the fixture directory so later upgrade tests see only their own inputs.
    restoreRunInstallPublishedMigrations($this->publishedMigrationSnapshot);
    expect(snapshotRunInstallPublishedMigrations())->toBe($this->publishedMigrationSnapshot);

    $panelProvider = app_path('Providers/Filament/RunInstallTestPanelProvider.php');
    if (File::exists($panelProvider)) {
        File::delete($panelProvider);
    }
});

afterEach(function (): void {
    releaseCapellInstallFilesystemLock();
    $this->workspace->restore();
});

function makeRunInstallInputData(
    array $packages = ['test'],
    ?int $userId = null,
    ?NewUserData $newUser = null,
    bool $demoContent = false,
    array $cachesToClear = [],
    bool $generateSitemap = false,
    bool $generateStaticSite = false,
    bool $freshInstall = false,
): InstallInputData {
    return new InstallInputData(
        siteUrl: 'https://example.com',
        packages: $packages,
        languages: ['en'],
        demoContent: $demoContent,
        cachesToClear: $cachesToClear,
        generateSitemap: $generateSitemap,
        generateStaticSite: $generateStaticSite,
        userId: $userId,
        newUser: $newUser,
        freshInstall: $freshInstall,
    );
}

it('reports numbered install steps before executing them', function (): void {
    $inputData = makeRunInstallInputData(packages: []);
    $events = [];

    $reporter = new class($events) implements ProgressReporter
    {
        public function __construct(private array &$events) {}

        public function step(string $label): void
        {
            $this->events[] = $label;
        }

        public function report(string $line): void {}

        public function error(string $line): void {}
    };

    app()->instance(InstallStepExecutor::class, new class($events)
    {
        public function __construct(private array &$events) {}

        public function execute(string $stepKey, InstallRunState $state): InstallRunState
        {
            $this->events[] = 'ran ' . $stepKey;

            return $state;
        }
    });

    RunInstallAction::run($inputData, $reporter);

    $expected = [];
    $steps = InstallPlan::steps($inputData)->values();
    foreach ($steps as $index => $step) {
        $expected[] = sprintf('[%d/%d] %s', $index + 1, $steps->count(), $step->label);
        $expected[] = 'ran ' . $step->key;
    }

    expect($expected)->not->toBeEmpty()
        ->and(array_slice($events, -count($expected)))->toBe($expected);
});

it('applies the site url and sees an extension installed meanwhile after a full run or a single step fails', function (string $entryPoint): void {
    config(['app.url' => 'https://before-install.test']);
    CapellCore::registerPackage('vendor/installed-meanwhile');

    $reporter = new class implements ProgressReporter
    {
        private bool $failed = false;

        public function step(string $label): void {}

        public function report(string $line): void {}

        public function error(string $line): void
        {
            if ($this->failed) {
                return;
            }

            // Another process installs the extension after this one has already remembered the list.
            $this->failed = true;
            expect(CapellCore::getInstalledExtensionNames())->not->toContain('vendor/installed-meanwhile');
            CapellExtension::withoutEvents(fn (): CapellExtension => CapellExtension::query()->create([
                'composer_name' => 'vendor/installed-meanwhile',
                'status' => ExtensionStatusEnum::Enabled,
                'enabled_at' => now(),
                'installed_at' => now(),
            ]));
        }
    };

    $inputData = new InstallInputData(
        siteUrl: 'not-a-valid-url',
        packages: [],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
    );

    $execute = match ($entryPoint) {
        'full run' => fn (): mixed => RunInstallAction::run($inputData, $reporter),
        'single step' => fn (): mixed => RunInstallStepAction::run(
            InstallPlan::STEP_PREFLIGHT_CHECKS,
            $inputData,
            $reporter,
        ),
        default => throw new InvalidArgumentException(sprintf('Unknown install entry point: %s', $entryPoint)),
    };

    expect($execute)->toThrow(RuntimeException::class, 'Install preflight failed:')
        ->and(config('app.url'))->toBe('not-a-valid-url')
        ->and(CapellCore::getInstalledExtensionNames())->toContain('vendor/installed-meanwhile');
})->with(['full run', 'single step']);

it('creates a new user and marks the package installed during install with newUser', function (): void {
    Storage::fake();
    stubPermissionMigration();
    $fakeFilesystem = new FakeMigrationFilesystem;
    $this->app->instance(MigrationFilesystemInterface::class, $fakeFilesystem);

    Artisan::registerCommand(new TestInstallCommand('test:install'));

    // Trigger LazilyRefreshDatabase before installing the kernel mock, so migrate:fresh
    // runs with the real kernel and the DB is fully initialised before we swap it.
    expect(User::query()->count())->toBe(0);

    // Clear the Artisan facade's cached kernel so subsequent Artisan::call() calls
    // use the mock rather than the previously resolved real kernel instance.
    bindRunInstallTestConsoleKernel();

    CapellCore::registerPackage(
        name: 'test',
        path: realpath(__DIR__ . '/../../../../tests/fixtures/install-package'),
    );

    $inputData = makeRunInstallInputData(
        newUser: new NewUserData(
            name: 'Install User',
            email: 'install@example.com',
            password: 'secret123',
        ),
    );

    RunInstallAction::run($inputData, new NullProgressReporter);

    /** @var class-string<Model> $userModel */
    $userModel = config('auth.providers.users.model');
    expect($userModel::query()->where('email', 'install@example.com')->exists())->toBeTrue();
    expect(CapellCore::isPackageInstalled('test'))->toBeTrue();
})->group('database-portability');

it('uses an existing user by id and marks the package installed', function (): void {
    Storage::fake();
    stubPermissionMigration();
    $fakeFilesystem = new FakeMigrationFilesystem;
    $this->app->instance(MigrationFilesystemInterface::class, $fakeFilesystem);

    Artisan::registerCommand(new TestInstallCommand('test:install'));

    $user = User::factory()->createOne();

    bindRunInstallTestConsoleKernel();

    CapellCore::registerPackage(
        name: 'test',
        path: realpath(__DIR__ . '/../../../../tests/fixtures/install-package'),
    );

    $inputData = makeRunInstallInputData(userId: $user->id);

    RunInstallAction::run($inputData, new NullProgressReporter);

    expect(CapellCore::isPackageInstalled('test'))->toBeTrue();
});

it('clears capell data but preserves users for fresh installs', function (): void {
    Storage::fake();
    stubPermissionMigration();
    $fakeFilesystem = new FakeMigrationFilesystem;
    $this->app->instance(MigrationFilesystemInterface::class, $fakeFilesystem);

    Artisan::registerCommand(new TestInstallCommand('test:install'));

    $user = User::factory()->createOne();
    Language::query()->create([
        'name' => 'Stale Language',
        'code' => 'stale',
    ]);

    $kernel = bindRunInstallTestConsoleKernel();
    $kernel->shouldReceive('call')
        ->once()
        ->with('db:wipe', ['--force' => true], Mockery::type(BufferedOutput::class))
        ->andReturnUsing(function (): int {
            Language::query()->delete();

            return 0;
        });
    CapellCore::registerPackage(
        name: 'test',
        path: realpath(__DIR__ . '/../../../../tests/fixtures/install-package'),
    );

    $inputData = makeRunInstallInputData(userId: $user->id, freshInstall: true);

    RunInstallAction::run($inputData, new NullProgressReporter);

    expect(User::query()->whereKey($user->id)->exists())->toBeTrue();
    expect(Schema::hasTable('languages') && Language::query()->where('code', 'stale')->exists())->toBeFalse();
    expect(CapellCore::isPackageInstalled('test'))->toBeTrue();
});

it('skips package installation when no packages are selected', function (): void {
    Storage::fake();
    stubPermissionMigration();
    $fakeFilesystem = new FakeMigrationFilesystem;
    $this->app->instance(MigrationFilesystemInterface::class, $fakeFilesystem);

    Artisan::registerCommand(new TestInstallCommand('test:install'));

    $user = User::factory()->createOne();

    bindRunInstallTestConsoleKernel();

    CapellCore::registerPackage(
        name: 'test',
        path: realpath(__DIR__ . '/../../../../tests/fixtures/install-package'),
    );

    $inputData = makeRunInstallInputData(packages: [], userId: $user->id);

    RunInstallAction::run($inputData, new NullProgressReporter);

    expect(CapellCore::isPackageInstalled('test'))->toBeFalse();
});

it('does not run core package install commands from the final core completion step', function (): void {
    TestInstallCommand::reset();

    Artisan::registerCommand(new TestInstallCommand('capell-core:install-test'));

    CapellCore::registerPackage(
        name: 'capell-app/capell',
        installCommand: 'capell-core:install-test',
    );

    RunInstallStepAction::run(
        InstallPlan::STEP_MARK_CORE_INSTALLED,
        makeRunInstallInputData(packages: ['capell-app/capell']),
        new NullProgressReporter,
    );

    expect(TestInstallCommand::$executionOrder)->not->toContain('capell-core:install-test');
});

it('fails the install when admin panel integration command fails', function (): void {
    Storage::fake();
    stubPermissionMigration();
    $fakeFilesystem = new FakeMigrationFilesystem;
    $this->app->instance(MigrationFilesystemInterface::class, $fakeFilesystem);
    writeRunInstallTestPanelProvider();

    expect(User::query()->count())->toBe(0);

    $kernel = bindRunInstallTestConsoleKernel(['filament:install' => true, 'capell:doctor' => true, 'capell:admin-setup' => true]);
    $kernel->shouldReceive('call')->zeroOrMoreTimes()->andReturnUsing(
        fn (string $command): int => $command === 'capell:admin-setup' ? 1 : 0,
    );
    $kernel->shouldReceive('output')->zeroOrMoreTimes()->andReturn('No Filament panels found.');

    CapellCore::registerPackage(name: 'capell-app/admin');

    $inputData = new InstallInputData(
        siteUrl: 'https://example.com',
        packages: ['capell-app/admin'],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        newUser: new NewUserData(
            name: 'Install User',
            email: 'install@example.com',
            password: 'secret123',
        ),
        seedDefaultData: false,
        integrateAdminPanel: true,
    );

    expect(fn (): mixed => RunInstallAction::run($inputData, new NullProgressReporter))
        ->toThrow(RuntimeException::class, "Command 'capell:admin-setup' failed with exit code 1.");
});

it('fails an install step when admin panel integration command fails', function (): void {
    CapellCore::registerPackage(name: 'capell-app/admin');

    $kernel = Mockery::mock(ConsoleKernel::class);
    $kernel->shouldReceive('all')->andReturn(['capell:admin-setup' => true]);
    $kernel->shouldReceive('call')->once()->with(
        'capell:admin-setup',
        Mockery::on(fn (array $arguments): bool => ($arguments['--integration-only'] ?? false) === true),
        Mockery::type(BufferedOutput::class),
    )->andReturn(1);
    $kernel->shouldReceive('output')->zeroOrMoreTimes()->andReturn('No Filament panels found.');
    $kernel->shouldReceive('registerCommand')->zeroOrMoreTimes();
    $this->app->instance(ConsoleKernel::class, $kernel);
    Artisan::clearResolvedInstances();

    $inputData = new InstallInputData(
        siteUrl: 'https://example.com',
        packages: ['capell-app/admin'],
        languages: ['en'],
        demoContent: false,
        cachesToClear: [],
        generateSitemap: false,
        generateStaticSite: false,
        seedDefaultData: false,
        integrateAdminPanel: true,
    );

    expect(fn (): mixed => RunInstallStepAction::run(
        InstallPlan::STEP_INTEGRATE_ADMIN_PANEL,
        $inputData,
        new NullProgressReporter,
    ))->toThrow(RuntimeException::class, "Command 'capell:admin-setup' failed with exit code 1.");
});

it('restores published migrations and honours the host vendor stubs across repeated teardown', function (bool $hasHostStub): void {
    $originalBasePath = app()->basePath();
    $originalDatabasePath = app()->databasePath();
    $originalConnection = DB::getDefaultConnection();
    $sandbox = storage_path('framework/testing/install-published-migrations-' . bin2hex(random_bytes(8)));
    $hostPackage = $sandbox . '/host/vendor/spatie/laravel-activitylog';
    File::ensureDirectoryExists($sandbox . '/migrations');
    File::ensureDirectoryExists($hostPackage . '/database/migrations');
    $stub = $hostPackage . '/database/migrations/add_event_column_to_activity_log_table.php.stub';
    $hostStubContents = '<?php /* host event migration */';
    if ($hasHostStub) {
        File::put($stub, $hostStubContents);
    }

    config()->set('database.connections.install_publish_fixture', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    DB::setDefaultConnection('install_publish_fixture');
    app()->setBasePath($sandbox . '/host');
    app()->useDatabasePath($sandbox);
    try {
        $existing = database_path('migrations/existing.php');
        File::put($existing, '<?php /* pre-existing fixture */');
        File::chmod($existing, 0640);
        $snapshot = snapshotRunInstallPublishedMigrations();
        PublishVendorMigrationsAction::run(new NullProgressReporter);
        $published = database_path('migrations/2026_05_10_190828_add_event_column_to_activity_log_table.php');
        expect(File::exists($published))->toBe($hasHostStub);
        if ($hasHostStub) {
            expect(File::get($published))->toBe($hostStubContents);
        }

        File::put($existing, '<?php /* changed by fixture */');
        restoreRunInstallPublishedMigrations($snapshot);
        expect(snapshotRunInstallPublishedMigrations())->toBe($snapshot);
        restoreRunInstallPublishedMigrations($snapshot);
        expect(snapshotRunInstallPublishedMigrations())->toBe($snapshot);
    } finally {
        app()->setBasePath($originalBasePath);
        app()->useDatabasePath($originalDatabasePath);
        DB::setDefaultConnection($originalConnection);
        DB::purge('install_publish_fixture');
        File::deleteDirectory($sandbox);
    }
})->with(['host stub present' => true, 'host stub absent' => false]);
