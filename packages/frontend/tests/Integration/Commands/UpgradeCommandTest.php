<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\RunPublishedDatabaseMigrationsAction;
use Capell\Core\Data\MigrationRunResult;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Support\Stubs\FakeMigrationFilesystem;
use Capell\Frontend\Console\Commands\UpgradeCommand;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Capell\Tests\Support\OwnedApplicationPaths;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

it('runs to the end by itself and applies the new migrations of installed packages', function (): void {
    $workspace = new OwnedApplicationPaths(app());
    $package = $workspace->root . '/extension';
    File::ensureDirectoryExists($package . '/database/migrations');
    File::put($package . '/database/migrations/2099_01_01_000001_create_frontend_upgrade_probe_table.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('frontend_upgrade_probe', fn (Blueprint $table) => $table->id());
            }
        };
        PHP);
    CapellCore::registerPackage('vendor/frontend-upgrade-probe', type: PackageTypeEnum::Plugin, path: $package);
    CapellCore::forcePackageInstalled('vendor/frontend-upgrade-probe');

    // A core migration that arrived with the new release and has not run yet.
    Schema::drop('metric_events');
    DB::table('migrations')->where('migration', '2026_07_22_000003_create_metric_events_table')->delete();

    try {
        $exitCode = Artisan::call('capell:frontend-upgrade');

        expect($exitCode)->toBe(Command::SUCCESS, Artisan::output())
            ->and(Schema::hasTable('frontend_upgrade_probe'))->toBeTrue()
            ->and(Schema::hasTable('metric_events'))->toBeTrue()
            // The settings and asset steps come after the migrations.
            ->and(File::allFiles(database_path('settings')))->not->toBeEmpty()
            ->and(File::allFiles(public_path()))->not->toBeEmpty();
    } finally {
        $workspace->restore();
    }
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

    // The real path: publishing refuses a release reached through a symlink, as macOS's own temporary folder is.
    $deploymentRoot = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . '/capell-export-deploy-' . bin2hex(random_bytes(8));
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

it('stops with the reason when the new migrations cannot be copied', function (): void {
    config()->set('capell.release_root_mode', 'immutable');

    expect(Artisan::call('capell:frontend-upgrade'))->toBe(Command::FAILURE)
        ->and(Artisan::output())->toContain('CAPELL_RELEASE_ROOT_MODE');
});

it('says which step stopped when a migration breaks', function (): void {
    $calls = [];
    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem);
    // The migrate command does not answer with an exit code here: it throws what the database said. The first answer set
    // on a mock wins, so this one comes before the helper's.
    RunPublishedDatabaseMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andThrow(new RuntimeException('Table "orders" is locked.'));

    expect(makeFrontendUpgradeCommand($calls)->handle())->toBe(Command::FAILURE)
        ->and($calls)->toBe([]);
});

it('stops before settings and assets when a schema migration fails', function (): void {
    $calls = [];
    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem);

    expect(makeFrontendUpgradeCommand(
        $calls,
        schemaMigrationExitCode: Command::FAILURE,
    )->handle())->toBe(Command::FAILURE)
        ->and($calls)->toBe([]);
});

function makeFrontendUpgradeCommand(
    array &$calls,
    int $schemaMigrationExitCode = Command::SUCCESS,
    int $settingsMigrationExitCode = Command::SUCCESS,
): UpgradeCommand {
    RunPublishedDatabaseMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturn(new MigrationRunResult($schemaMigrationExitCode, ''));

    $command = new class($calls, $settingsMigrationExitCode) extends UpgradeCommand
    {
        public function __construct(
            public array &$calls,
            private readonly int $settingsMigrationExitCode,
        ) {
            parent::__construct();
        }

        #[Override]
        public function call(mixed $command, array $arguments = []): int
        {
            $this->calls[] = [$command, $arguments];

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
