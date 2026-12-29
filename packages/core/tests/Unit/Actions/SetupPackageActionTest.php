<?php

declare(strict_types=1);

use Capell\Core\Actions\SetupPackageAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Tests\Support\Fixtures\Autoload\InstallSupportActionReporter;
use Capell\Core\Tests\Support\Fixtures\Autoload\LifecycleRecorderAction;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    LifecycleRecorderAction::reset();
});

afterEach(function (): void {
    LifecycleRecorderAction::reset();
});

it('runs the setup command via Artisan', function (): void {
    $invoked = false;
    Artisan::command('capell:test-setup-command', function () use (&$invoked): int {
        $invoked = true;

        return 0;
    });

    $package = new PackageData(
        name: 'TestPackage',
        type: PackageTypeEnum::Plugin,
        setupCommand: 'capell:test-setup-command',
    );

    SetupPackageAction::run($package);

    expect($invoked)->toBeTrue();
});

it('throws if the setup command does not exist', function (): void {
    $package = new PackageData(
        name: 'TestPackage',
        type: PackageTypeEnum::Plugin,
        setupCommand: 'capell:nonexistent-setup-command',
    );

    FakeProcessFactory::bind()->push(output: '{"commands":[{"name":"capell:test-setup-command"}]}');

    expect(fn () => SetupPackageAction::run($package))
        ->toThrow(Exception::class, "Setup command 'capell:nonexistent-setup-command' does not exist.");
});

it('does nothing if setupCommand is null', function (): void {
    $package = new PackageData(
        name: 'TestPackage',
        type: PackageTypeEnum::Plugin,
    );

    $reporter = new InstallSupportActionReporter;
    SetupPackageAction::run($package, [], $reporter);

    expect($reporter->lines)->toBe([]);
});

it('forwards artisan output to reporter when provided', function (): void {
    Artisan::command('capell:test-setup-reporter', function (): int {
        $this->line('setup done');

        return 0;
    });

    $package = new PackageData(
        name: 'TestPackage',
        type: PackageTypeEnum::Plugin,
        setupCommand: 'capell:test-setup-reporter',
    );

    $reported = [];
    $reporter = new class($reported) implements ProgressReporter
    {
        public function __construct(private array &$reported) {}

        #[Override]
        public function step(string $label): void {}

        #[Override]
        public function report(string $line): void
        {
            $this->reported[] = $line;
        }

        #[Override]
        public function error(string $line): void {}
    };

    SetupPackageAction::run($package, [], $reporter);

    expect($reported)->toContain('setup done');
});

it('uses a cli php executable when the configured binary points at php fpm', function (): void {
    $temporaryDirectory = storage_path('framework/testing/setup-package-action-' . uniqid());
    File::makeDirectory($temporaryDirectory, 0755, true);

    $commandLogPath = $temporaryDirectory . '/command.log';
    $fakePhpPath = $temporaryDirectory . '/php';
    $fakePhpFpmPath = $temporaryDirectory . '/php-fpm';

    File::put($fakePhpPath, "#!/bin/sh\necho \"$0 $@\" > " . escapeshellarg($commandLogPath) . "\nexit 0\n");
    File::put($fakePhpFpmPath, "#!/bin/sh\necho \"Usage: php-fpm\" >&2\nexit 64\n");
    chmod($fakePhpPath, 0755);
    chmod($fakePhpFpmPath, 0755);

    // The highest-priority configured binary is php-fpm, which cannot run a
    // script. The resolver must skip it and fall through to the next candidate —
    // here a CLI php that records the command line it was handed, so the test
    // fails both if php-fpm is executed and if the fallback never runs.
    config(['capell.process.php_binary' => $fakePhpFpmPath]);
    putenv('CAPELL_PHP_BINARY=' . $fakePhpPath);

    try {
        Artisan::command('capell:admin-setup', fn (): int => 0);

        $package = new PackageData(
            name: 'capell-app/admin',
            type: PackageTypeEnum::Plugin,
            setupCommand: 'capell:admin-setup',
        );

        SetupPackageAction::run($package, ['assets' => ['resources/css/app.css', 'resources/js/app.js']]);

        expect(File::get($commandLogPath))
            ->toContain($fakePhpPath)
            ->toContain('artisan capell:admin-setup')
            ->not->toContain('memory_limit')
            ->toContain('--no-interaction')
            ->toContain('--assets=resources/css/app.css')
            ->toContain('--assets=resources/js/app.js');
    } finally {
        putenv('CAPELL_PHP_BINARY');

        File::deleteDirectory($temporaryDirectory);
        config(['capell.process.php_binary' => null]);
    }
});

it('edits the panel provider in a process apart from the one that makes the content', function (): void {
    $directory = storage_path('framework/testing/setup-package-action-' . uniqid());
    File::ensureDirectoryExists($directory . '/app/Providers/Filament');
    File::put($directory . '/app/Providers/Filament/AdminPanelProvider.php', '<?php');
    File::put($directory . '/php', "#!/bin/sh\necho \"$@\" >> " . escapeshellarg($directory . '/commands') . "\nexit 0\n");
    chmod($directory . '/php', 0755);
    $appPath = app_path();
    app()->useAppPath($directory . '/app');
    config(['capell.process.php_binary' => $directory . '/php']);

    try {
        $package = new PackageData(name: 'capell-app/admin', type: PackageTypeEnum::Plugin, setupCommand: 'capell:admin-setup');
        SetupPackageAction::run($package, ['skip-panel-integration' => false]);
        $commands = File::lines($directory . '/commands')->filter()->values()->all();

        expect($commands)->toHaveCount(2)
            ->and($commands[0])->toContain('--skip-panel-integration')->not->toContain('--integration-only')
            ->and($commands[1])->toContain('--integration-only')->not->toContain('--skip-panel-integration');

        // Somebody who edits the panel themselves gets no second process.
        SetupPackageAction::run($package, ['skip-panel-integration' => true]);

        expect(File::lines($directory . '/commands')->filter()->count())->toBe(3);
    } finally {
        app()->useAppPath($appPath);
        config(['capell.process.php_binary' => null]);
        File::deleteDirectory($directory);
    }
});

it('prefers setup lifecycle actions over the admin setup fresh process adapter', function (): void {
    $package = new PackageData(
        name: 'capell-app/admin',
        type: PackageTypeEnum::Plugin,
        setupCommand: 'capell:admin-setup',
        setupAction: LifecycleRecorderAction::class,
    );

    SetupPackageAction::run($package, ['assets' => ['resources/css/app.css']], null, false);

    expect(LifecycleRecorderAction::$calls)->toBe([
        [
            'package' => 'capell-app/admin',
            'arguments' => ['assets' => ['resources/css/app.css']],
        ],
    ]);
});

it('rejects legacy admin setup commands in web mode instead of using the fresh process adapter', function (): void {
    $package = new PackageData(
        name: 'capell-app/admin',
        type: PackageTypeEnum::Plugin,
        setupCommand: 'capell:admin-setup',
    );

    expect(fn () => SetupPackageAction::run($package, [], null, false))
        ->toThrow(RuntimeException::class, 'web-triggered package lifecycle work must use a lifecycle Action');
});

it('streams admin setup process output to the progress reporter', function (): void {
    $temporaryDirectory = storage_path('framework/testing/setup-package-action-' . uniqid());
    File::makeDirectory($temporaryDirectory, 0755, true);

    $fakePhpPath = $temporaryDirectory . '/php';
    File::put($fakePhpPath, "#!/bin/sh\necho \"Admin setup: creating layouts\"\necho \"Admin setup: syncing dashboard Filament widget settings\" >&2\nexit 0\n");
    chmod($fakePhpPath, 0755);
    config(['capell.process.php_binary' => $fakePhpPath]);

    $reportedLines = [];
    $reporter = new class($reportedLines) implements ProgressReporter
    {
        public function __construct(private array &$reportedLines) {}

        #[Override]
        public function step(string $label): void {}

        #[Override]
        public function report(string $line): void
        {
            $this->reportedLines[] = $line;
        }

        #[Override]
        public function error(string $line): void {}
    };

    try {
        Artisan::command('capell:admin-setup', fn (): int => 0);

        $package = new PackageData(
            name: 'capell-app/admin',
            type: PackageTypeEnum::Plugin,
            setupCommand: 'capell:admin-setup',
        );

        SetupPackageAction::run($package, [], $reporter);

        expect($reportedLines)
            ->toContain('Admin setup: creating layouts')
            ->toContain('Admin setup: syncing dashboard Filament widget settings');
    } finally {
        File::deleteDirectory($temporaryDirectory);
        config(['capell.process.php_binary' => null]);
    }
});

it('throws setup command failure details without reporting them twice', function (): void {
    $temporaryDirectory = storage_path('framework/testing/setup-package-action-' . uniqid());
    File::makeDirectory($temporaryDirectory, 0755, true);

    $fakePhpPath = $temporaryDirectory . '/php';
    File::put($fakePhpPath, "#!/bin/sh\necho \"database column missing\" >&2\nexit 2\n");
    chmod($fakePhpPath, 0755);
    config(['capell.process.php_binary' => $fakePhpPath]);

    $reportedLines = [];
    $reportedErrors = [];
    $reporter = new class($reportedLines, $reportedErrors) implements ProgressReporter
    {
        public function __construct(private array &$reportedLines, private array &$reportedErrors) {}

        #[Override]
        public function step(string $label): void {}

        #[Override]
        public function report(string $line): void
        {
            $this->reportedLines[] = $line;
        }

        #[Override]
        public function error(string $line): void
        {
            $this->reportedErrors[] = $line;
        }
    };

    try {
        Artisan::command('capell:admin-setup', fn (): int => 0);

        $package = new PackageData(
            name: 'capell-app/admin',
            type: PackageTypeEnum::Plugin,
            setupCommand: 'capell:admin-setup',
        );

        expect(fn () => SetupPackageAction::run($package, [], $reporter))
            ->toThrow(Exception::class, 'Output: database column missing');

        expect($reportedLines)
            ->toBe(['database column missing'])
            ->and($reportedErrors)->toBeEmpty();
    } finally {
        File::deleteDirectory($temporaryDirectory);
        config(['capell.process.php_binary' => null]);
    }
});
