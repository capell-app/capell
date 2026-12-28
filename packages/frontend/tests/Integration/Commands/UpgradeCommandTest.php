<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\RunPublishedDatabaseMigrationsAction;
use Capell\Core\Data\MigrationRunResult;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Support\Stubs\FakeMigrationFilesystem;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Capell\Frontend\Tests\Support\FrontendLifecycleHost;
use Capell\Tests\Support\OwnedApplicationPaths;
use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $this->host = null;
});

afterEach(function (): void {
    $this->host?->restore();
});

/** A site that still has the built files of an earlier release. */
function hostBeforeFrontendUpgrade(int|Throwable $schemaMigration = Command::SUCCESS): FrontendLifecycleHost
{
    RunPublishedDatabaseMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturnUsing(static fn (): MigrationRunResult => is_int($schemaMigration)
            ? new MigrationRunResult($schemaMigration, '')
            : throw $schemaMigration);
    $host = new FrontendLifecycleHost(app());
    File::ensureDirectoryExists(public_path('vendor/capell-frontend'));
    File::put(public_path('vendor/capell-frontend/manifest.json'), 'earlier release');

    return $host;
}

it('brings the published files and settings of a site up to date, and leaves packages that are not installed alone', function (): void {
    $this->host = hostBeforeFrontendUpgrade();
    // A package that is present but not installed registers its migrations all the same.
    File::ensureDirectoryExists(base_path('not-installed'));
    File::put(base_path('not-installed/2026_01_01_000000_create_not_installed_records_table.php'), <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('not_installed_records', static fn ($table) => $table->id());
    }
};
PHP);
    resolve('migrator')->path(base_path('not-installed'));

    expect(Artisan::call('capell:frontend-upgrade'))->toBe(Command::SUCCESS)
        ->and(File::get(public_path('vendor/capell-frontend/manifest.json')))
        ->toBe(File::get(dirname(__DIR__, 3) . '/publishes/build/manifest.json'))
        ->and(config_path('paginateroute.php'))->toBeFile()
        ->and(DB::table('settings')->where('group', 'frontend')->pluck('name')->all())
        ->toContain('minify_html', 'scheduled_publication_invalidation_checkpoint')
        ->and(Schema::hasTable('not_installed_records'))->toBeFalse();
});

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

        app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem);
        RunPublishedDatabaseMigrationsAction::mock()
            ->shouldReceive('handle')
            ->andReturn(new MigrationRunResult(Command::SUCCESS, ''));
        // The rest of the upgrade would write into the folder every test shares.
        FrontendLifecycleHost::replaceCommand('vendor:publish {--tag=} {--force}', Command::SUCCESS);
        FrontendLifecycleHost::replaceCommand('migrate {--path=} {--force}', Command::SUCCESS);
        expect(Artisan::call('capell:frontend-upgrade'))->toBe(Command::SUCCESS)
            ->and(File::exists($store->root() . '/old.html'))->toBeFalse()
            ->and($store->hasCurrentLivewireVersion())->toBeFalse();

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

/** The command stopped with these words, and the site still has what it had. */
function expectFrontendUpgradeToStop(string ...$words): void
{
    $output = new BufferedOutput;

    expect(Artisan::call('capell:frontend-upgrade', [], $output))->toBe(Command::FAILURE)
        ->and($output->fetch())->toContain(...$words)
        ->and(DB::table('settings')->where('group', 'frontend')->exists())->toBeFalse()
        ->and(File::get(public_path('vendor/capell-frontend/manifest.json')))->toBe('earlier release')
        ->and(config_path('paginateroute.php'))->not->toBeFile();
}

it('fails before publishing assets when frontend settings migrations fail', function (): void {
    $host = hostBeforeFrontendUpgrade();
    $this->host = $host;
    $host->failMigrating();

    expectFrontendUpgradeToStop(__('capell-frontend::messages.frontend_settings_migrations_failed'));
});

it('stops with the reason when the new migrations may not be copied', function (): void {
    $this->host = hostBeforeFrontendUpgrade();
    config()->set('capell.release_root_mode', 'immutable');

    expectFrontendUpgradeToStop('CAPELL_RELEASE_ROOT_MODE');
});

it('runs no migration when copying the new ones fails', function (): void {
    // Were the schema migrations reached, this failure would not be the one the person reads.
    $this->host = hostBeforeFrontendUpgrade(Command::FAILURE);
    FrontendLifecycleHost::replaceCommand('capell:publish-migrations {--type=} {--items=*} {--path=}', Command::FAILURE);

    expectFrontendUpgradeToStop(__('capell-frontend::messages.frontend_migration_publish_failed'));
});

it('says which step stopped, and why, when a migration breaks', function (): void {
    // The migrate command does not answer with an exit code here: it throws what the database said.
    $this->host = hostBeforeFrontendUpgrade(new RuntimeException('Table "orders" is locked.'));

    expectFrontendUpgradeToStop(__('capell-frontend::messages.frontend_schema_migrations_failed'), 'Table "orders" is locked.');
});

it('stops before settings and assets when a schema migration fails', function (): void {
    $this->host = hostBeforeFrontendUpgrade(Command::FAILURE);

    expectFrontendUpgradeToStop(__('capell-frontend::messages.frontend_schema_migrations_failed'));
});
