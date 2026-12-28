<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\RunPublishedDatabaseMigrationsAction;
use Capell\Core\Data\MigrationRunResult;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Support\Stubs\FakeMigrationFilesystem;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Capell\Frontend\Tests\Support\FrontendLifecycleHost;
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
function hostBeforeFrontendUpgrade(int $schemaMigrationExitCode = Command::SUCCESS): FrontendLifecycleHost
{
    RunPublishedDatabaseMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturn(new MigrationRunResult($schemaMigrationExitCode, ''));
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

it('fails before publishing assets when frontend settings migrations fail', function (): void {
    $host = hostBeforeFrontendUpgrade();
    $this->host = $host;
    $host->failMigrating();

    expect(Artisan::call('capell:frontend-upgrade'))->toBe(Command::FAILURE)
        ->and(File::get(public_path('vendor/capell-frontend/manifest.json')))->toBe('earlier release')
        ->and(config_path('paginateroute.php'))->not->toBeFile();
});

it('fails before schema and settings migrations when core migration publishing fails', function (): void {
    // Were the schema migrations reached, this failure would not be the one the person reads.
    $host = hostBeforeFrontendUpgrade(schemaMigrationExitCode: Command::FAILURE);
    $this->host = $host;
    $host->failPublishing('capell-migrations');

    $output = new BufferedOutput;

    expect(Artisan::call('capell:frontend-upgrade', [], $output))->toBe(Command::FAILURE)
        ->and($output->fetch())->toContain(__('capell-frontend::messages.frontend_migration_publish_failed'))
        ->and(File::glob(database_path('settings/*.php')))->toBe([])
        ->and(DB::table('settings')->where('group', 'frontend')->exists())->toBeFalse()
        ->and(File::get(public_path('vendor/capell-frontend/manifest.json')))->toBe('earlier release');
});

it('fails before settings publication when core schema migrations fail', function (): void {
    $this->host = hostBeforeFrontendUpgrade(schemaMigrationExitCode: Command::FAILURE);

    expect(Artisan::call('capell:frontend-upgrade'))->toBe(Command::FAILURE)
        ->and(File::glob(database_path('settings/*.php')))->toBe([])
        ->and(DB::table('settings')->where('group', 'frontend')->exists())->toBeFalse()
        ->and(File::get(public_path('vendor/capell-frontend/manifest.json')))->toBe('earlier release');
});
