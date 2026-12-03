<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\RunPublishedDatabaseMigrationsAction;
use Capell\Core\Data\MigrationRunResult;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Support\Stubs\FakeMigrationFilesystem;
use Capell\Frontend\Console\Commands\UpgradeCommand;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

it('runs frontend upgrade command successfully', function (): void {
    $calls = [];
    $filesystem = new FakeMigrationFilesystem;
    app()->instance(MigrationFilesystemInterface::class, $filesystem);

    $exitCode = makeFrontendUpgradeCommand($calls)->handle();

    expect($exitCode)->toBe(0)
        ->and($calls)->toContain([
            'vendor:publish', ['--tag' => 'capell-migrations'],
        ])
        ->and(collect($calls)->contains(
            fn (array $call): bool => $call[0] === 'migrate' && ! array_key_exists('--path', $call[1]),
        ))->toBeFalse()
        ->and($calls)->toContain([
            'migrate', ['--path' => 'database/settings', '--force' => true],
        ])
        ->and($calls)->toContain([
            'vendor:publish', ['--tag' => 'capell-frontend-assets', '--force' => true],
        ])
        ->and($calls)->toContain([
            'vendor:publish', ['--tag' => 'capell-frontend-publish'],
        ])
        ->and(collect($filesystem->calls)->contains(
            fn (array $call): bool => $call[0] === 'fileExists'
                && str_ends_with(
                    (string) $call[1],
                    '/database/settings/2026_07_29_000001_add_scheduled_publication_invalidation_checkpoint.php',
                ),
        ))->toBeTrue();
});

it('withdraws stale exports during upgrade before switching and regenerating', function (?string $version): void {
    $store = resolve(StaticPageArtifactStore::class);
    config(['capell-frontend.static_artifacts_path' => $store->root()]);
    File::ensureDirectoryExists($store->root());
    File::put($store->root() . '/old.html', '<html>Old Livewire snapshot</html>');
    File::put($store->root() . '/asset.txt', 'Retained asset');
    $manifest = ['artifacts' => [['file' => 'old.html']]];
    if ($version !== null) {
        $manifest['livewire_version'] = $version;
    }

    $store->writeManifest($manifest);

    $deploymentRoot = sys_get_temp_dir() . '/capell-export-deploy-' . bin2hex(random_bytes(8));
    $incoming = $deploymentRoot . '/releases/incoming';
    $previous = $deploymentRoot . '/releases/previous';
    File::ensureDirectoryExists($incoming);
    File::ensureDirectoryExists($previous);
    symlink($previous, $deploymentRoot . '/current');
    $originalBasePath = app()->basePath();
    app()->useStoragePath(app()->storagePath());
    // Boot Artisan from the real application before simulating a release base path.
    Artisan::all();
    app()->setBasePath($incoming);

    try {
        expect(Artisan::call('capell:generate-html'))->toBe(Command::FAILURE)
            ->and(Artisan::output())->toContain('stale release');

        $calls = [];
        app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem);
        expect(makeFrontendUpgradeCommand($calls)->handle())->toBe(Command::SUCCESS)
            ->and(File::exists($store->root() . '/old.html'))->toBeFalse()
            ->and($store->hasCurrentLivewireVersion())->toBeFalse()
            ->and($calls)->toContain([
                'vendor:publish', ['--tag' => 'capell-frontend-assets', '--force' => true],
            ]);

        File::delete($deploymentRoot . '/current');
        symlink($incoming, $deploymentRoot . '/current');
        clearstatcache(true);

        expect(Artisan::call('capell:generate-html', ['--check' => true]))->toBe(Command::FAILURE)
            ->and(Artisan::call('capell:generate-html', ['--site' => 1]))->toBe(Command::FAILURE)
            ->and(Artisan::call('capell:generate-html'))->toBe(Command::SUCCESS)
            ->and($store->readManifest()['livewire_version'] ?? null)->toBe(InstalledVersions::getVersion('livewire/livewire'))
            ->and(File::get($store->root() . '/asset.txt'))->toBe('Retained asset')
            ->and(Artisan::call('capell:generate-html', ['--check' => true]))->toBe(Command::SUCCESS);
    } finally {
        app()->setBasePath($originalBasePath);
        File::delete($deploymentRoot . '/current');
        File::deleteDirectory($deploymentRoot);
        File::deleteDirectory($store->root());
    }
})->with(['unstamped' => [null], 'old Livewire version' => ['4.4.8.0']]);

it('fails before publishing assets when frontend settings migrations fail', function (): void {
    $calls = [];
    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem);

    expect(makeFrontendUpgradeCommand(
        $calls,
        settingsMigrationExitCode: Command::FAILURE,
    )->handle())->toBe(Command::FAILURE)
        ->and($calls)->not->toContain([
            'vendor:publish', ['--tag' => 'capell-frontend-assets', '--force' => true],
        ])
        ->not->toContain([
            'vendor:publish', ['--tag' => 'capell-frontend-publish'],
        ]);
});

it('fails before schema and settings migrations when core migration publishing fails', function (): void {
    $calls = [];
    $filesystem = new FakeMigrationFilesystem;
    app()->instance(MigrationFilesystemInterface::class, $filesystem);

    expect(makeFrontendUpgradeCommand(
        $calls,
        migrationPublishExitCode: Command::FAILURE,
    )->handle())->toBe(Command::FAILURE)
        ->and($calls)->toBe([
            ['vendor:publish', ['--tag' => 'capell-migrations']],
        ])
        ->and($filesystem->calls)->toBe([]);
});

it('fails before settings publication when core schema migrations fail', function (): void {
    $calls = [];
    $filesystem = new FakeMigrationFilesystem;
    app()->instance(MigrationFilesystemInterface::class, $filesystem);

    expect(makeFrontendUpgradeCommand(
        $calls,
        schemaMigrationExitCode: Command::FAILURE,
    )->handle())->toBe(Command::FAILURE)
        ->and($calls)->toBe([
            ['vendor:publish', ['--tag' => 'capell-migrations']],
        ])
        ->and($filesystem->calls)->toBe([]);
});

function makeFrontendUpgradeCommand(
    array &$calls,
    int $migrationPublishExitCode = Command::SUCCESS,
    int $schemaMigrationExitCode = Command::SUCCESS,
    int $settingsMigrationExitCode = Command::SUCCESS,
): UpgradeCommand {
    RunPublishedDatabaseMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturn(new MigrationRunResult($schemaMigrationExitCode, ''));

    $command = new class($calls, $migrationPublishExitCode, $settingsMigrationExitCode) extends UpgradeCommand
    {
        public function __construct(
            public array &$calls,
            private readonly int $migrationPublishExitCode,
            private readonly int $settingsMigrationExitCode,
        ) {
            parent::__construct();
        }

        #[Override]
        public function call(mixed $command, array $arguments = []): int
        {
            $this->calls[] = [$command, $arguments];

            if ($command === 'vendor:publish' && $arguments === ['--tag' => 'capell-migrations']) {
                return $this->migrationPublishExitCode;
            }

            if ($command === 'migrate' && $arguments === [
                '--path' => 'database/settings',
                '--force' => true,
            ]) {
                return $this->settingsMigrationExitCode;
            }

            return self::SUCCESS;
        }
    };

    $command->setLaravel(app());
    $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput));

    return $command;
}
