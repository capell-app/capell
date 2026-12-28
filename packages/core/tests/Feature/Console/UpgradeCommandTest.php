<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Feature\Console;

use Capell\Core\Actions\Install\FindTableCollisionsAction;
use Capell\Core\Actions\RuntimeRefresh\RestartQueueWorkersAction;
use Capell\Core\Actions\Upgrade\ReadLatestInstalledVersionsAction;
use Capell\Core\Actions\Upgrade\RecordUpgradeRunEventAction;
use Capell\Core\Actions\Upgrade\ResolveAdminViewDirectoryAction;
use Capell\Core\Actions\Upgrade\ResolveInstalledComposerVersionsAction;
use Capell\Core\Actions\Upgrade\RunCapellUpgradeAction;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\Upgrade\UpgradeRunEventLevel;
use Capell\Core\Enums\Upgrade\UpgradeRunStatus;
use Capell\Core\Enums\Upgrade\UpgradeStage;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Page;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Core\Models\UpgradeRun;
use Capell\Core\Models\UpgradeRunEvent;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Capell\Core\Tests\Feature\Console\Fixtures\CmdTrackedStep;
use Capell\Core\Tests\Feature\Console\Fixtures\MissingDependencyStep;
use Capell\Core\Tests\Feature\Console\Fixtures\ReportOnlyMutatingStep;
use Capell\Core\Tests\Support\HostMigrationIsolation;
use Composer\InstalledVersions;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Override;
use RuntimeException;

beforeEach(function (): void {
    $this->beforeApplicationDestroyed(HostMigrationIsolation::setUp(app()));

    CmdTrackedStep::$runs = 0;
    ReportOnlyMutatingStep::$shouldRunCalls = 0;
    app()->tag([CmdTrackedStep::class], 'capell.upgrade-steps');

    // Register stub commands for ones the upgrade pipeline dispatches but testbench lacks.
    Artisan::command('settings:migrate {--force}', fn (): int => Command::SUCCESS)->describe('stub');
    Artisan::command('optimize:clear', fn (): int => Command::SUCCESS)->describe('stub');
    Artisan::command('capell:html-cache:clear', fn (): int => Command::SUCCESS)->describe('stub');
    Artisan::command('capell:test-failing-upgrade', fn (): int => Command::FAILURE)->describe('stub');
});

it('rebuilds the package cache after optimize:clear so the runtime role manifests stay complete', function (): void {
    // The test harness skips optimize:clear through configuration; enabling it makes the clear real.
    config(['capell.install.skip_optimize_clear' => false]);
    $calls = [];
    Artisan::command('optimize:clear', function () use (&$calls): int {
        $calls[] = 'optimize:clear';

        return Command::SUCCESS;
    })->describe('stub');
    Artisan::command('capell:package-cache', function () use (&$calls): int {
        $calls[] = 'capell:package-cache';

        return Command::SUCCESS;
    })->describe('stub');

    artisanCommand('capell:upgrade', ['--force' => true])->assertSuccessful();

    expect($calls)->toBe(['optimize:clear', 'capell:package-cache']);
});

it('restarts queue workers before anything changes and again when the upgrade ends', function (): void {
    Cache::forget('illuminate:queue:restart');
    $signalDuringUpgrade = null;
    config(['capell.install.skip_optimize_clear' => false]);
    Artisan::command('optimize:clear', function () use (&$signalDuringUpgrade): int {
        $signalDuringUpgrade = Cache::get('illuminate:queue:restart');
        // Clearing the caches takes the signal away, which is one reason to send it again.
        Cache::forget('illuminate:queue:restart');

        return Command::SUCCESS;
    })->describe('stub');

    artisanCommand('capell:upgrade', ['--force' => true])->assertSuccessful();

    expect($signalDuringUpgrade)->toBeInt()
        ->and(Cache::get('illuminate:queue:restart'))->toBeInt();
});

it('finishes the upgrade when the restart signal cannot be written', function (): void {
    $cache = new Repository(new class extends ArrayStore
    {
        #[Override]
        public function put($key, $value, $seconds): bool
        {
            throw new RuntimeException('The cache cannot be written.');
        }
    });
    app()->instance(RestartQueueWorkersAction::class, new RestartQueueWorkersAction($cache));

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('could not be told to restart')
        ->assertSuccessful();
});

it('leaves queue workers alone in a dry run', function (): void {
    Cache::forget('illuminate:queue:restart');

    artisanCommand('capell:upgrade', ['--dry-run' => true])->assertSuccessful();

    expect(Cache::get('illuminate:queue:restart'))->toBeNull();
});

it('skips optimize:clear when the harness opts out through configuration', function (): void {
    config(['capell.install.skip_optimize_clear' => true]);
    $calls = [];
    Artisan::command('optimize:clear', function () use (&$calls): int {
        $calls[] = 'optimize:clear';

        return Command::SUCCESS;
    })->describe('stub');

    artisanCommand('capell:upgrade', ['--force' => true])->assertSuccessful();

    expect($calls)->toBe([]);
});

it('fails the upgrade when the package cache cannot be rebuilt after optimize:clear', function (): void {
    config(['capell.install.skip_optimize_clear' => false]);
    Artisan::command('capell:package-cache', fn (): int => Command::FAILURE)->describe('stub');

    artisanCommand('capell:upgrade', ['--force' => true])->assertFailed();
});

it('runs the full pipeline and records state in the log', function (): void {
    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])->assertSuccessful();

    expect(CmdTrackedStep::$runs)->toBe(1)
        ->and(UpgradeLogEntry::query()->steps()->where('key', 'core.cmd-tracked')->where('status', 'success')->exists())->toBeTrue()
        ->and(UpgradeLogEntry::query()->versionSnapshots()->where('key', 'capell-app/capell')->exists())->toBeTrue();
})->group('database-portability');

it('preserves applied settings while running a pending host migration exactly once', function (): void {
    $applied = '2025_11_20_000000_create_settings_table';
    $pending = '2099_01_01_000001_create_upgrade_command_fixture_table';
    $settings = DB::table('settings')->orderBy('id')->get()->all();
    expect(DB::table('migrations')->where('migration', $applied)->count())->toBe(1);

    File::put(database_path('migrations/' . $applied . '.php'), <<<'PHP'
        <?php

        declare(strict_types=1);

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('settings', function (Blueprint $table): void {
                    $table->id();
                });
            }
        };
        PHP);
    File::put(database_path('migrations/' . $pending . '.php'), <<<'PHP'
        <?php

        declare(strict_types=1);

        use Illuminate\Database\Migrations\Migration;
        use Illuminate\Database\Schema\Blueprint;
        use Illuminate\Support\Facades\Schema;

        return new class extends Migration
        {
            public function up(): void
            {
                Schema::create('upgrade_command_fixture', function (Blueprint $table): void {
                    $table->id();
                });
            }
        };
        PHP);

    expect(Schema::hasTable('upgrade_command_fixture'))->toBeFalse();

    for ($run = 0; $run < 2; $run++) {
        artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])->assertSuccessful();

        expect(Schema::hasTable('upgrade_command_fixture'))->toBeTrue()
            ->and(DB::table('settings')->orderBy('id')->get()->all())->toEqual($settings)
            ->and(DB::table('migrations')->where('migration', $applied)->count())->toBe(1)
            ->and(DB::table('migrations')->where('migration', $pending)->count())->toBe(1);
    }
});

it('records the Composer version of an upgraded extension so it is not reported as drifted', function (): void {
    $installed = InstalledVersions::getPrettyVersion('spatie/laravel-data');
    CapellExtension::query()->create([
        'composer_name' => 'spatie/laravel-data',
        'name' => 'laravel-data',
        'version' => '0.0.1',
        'status' => ExtensionStatusEnum::Enabled,
    ]);

    artisanCommand('capell:upgrade', ['--dry-run' => true])->assertSuccessful();

    expect(CapellExtension::query()->sole()->version)->toBe('0.0.1');

    artisanCommand('capell:upgrade', ['--force' => true])->assertSuccessful();

    expect(CapellExtension::query()->sole()->version)->toBe($installed);
});

it('skips already-applied steps on re-run', function (): void {
    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])->assertSuccessful();
    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])->assertSuccessful();

    expect(CmdTrackedStep::$runs)->toBe(1);
});

it('dry-run does not execute steps or write any upgrade state', function (): void {
    artisanCommand('capell:upgrade', ['--dry-run' => true, '--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('DRY RUN')
        ->expectsOutputToContain('Back up the database before you upgrade.')
        ->assertSuccessful();

    expect(CmdTrackedStep::$runs)->toBe(0)
        ->and(UpgradeLogEntry::query()->count())->toBe(0)
        ->and(UpgradeRun::query()->count())->toBe(0)
        ->and(UpgradeRunEvent::query()->count())->toBe(0);
});

it('reports readiness warnings successfully without creating upgrade state', function (): void {
    app()->tag([ReportOnlyMutatingStep::class], 'capell.upgrade-steps');
    $cacheSpy = Cache::spy();
    Process::fake();
    $migrationLockPath = storage_path('framework/cache/capell-database-migrations.lock');
    @unlink($migrationLockPath);

    artisanCommand('capell:upgrade', ['--dry-run' => true])
        ->expectsOutputToContain('Installed Composer versions')
        ->expectsOutputToContain('Pending core schema migrations')
        ->expectsOutputToContain('Pending settings migrations')
        ->expectsOutputToContain('Manifest audit')
        ->expectsOutputToContain('Published Admin views')
        ->expectsOutputToContain('Back up the database before you upgrade.')
        ->doesntExpectOutputToContain('pending status')
        ->assertSuccessful();

    expect(CmdTrackedStep::$runs)->toBe(0)
        ->and(ReportOnlyMutatingStep::$shouldRunCalls)->toBe(0)
        ->and(UpgradeLogEntry::query()->count())->toBe(0)
        ->and(UpgradeRun::query()->count())->toBe(0)
        ->and(UpgradeRunEvent::query()->count())->toBe(0)
        ->and(file_exists($migrationLockPath))->toBeFalse();

    $cacheSpy->shouldNotHaveReceived('lock');
    Process::assertNothingRan();
});

it('reports the versioned upgrade guidance for the installed range', function (): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => '1.0.0']);
    UpgradeLogEntry::query()->create([
        'type' => 'version_snapshot', 'key' => 'capell-app/core', 'package' => 'capell-app/core',
        'status' => 'recorded', 'ran_at' => now()->subDay(), 'meta' => ['to_version' => '0.9.0'],
    ]);

    artisanCommand('capell:upgrade', ['--dry-run' => true])
        ->expectsOutputToContain('Versioned upgrade guide')
        ->expectsOutputToContain('Back up the database, environment and storage')
        ->assertSuccessful();
});

it('reports published Admin view differences during a dry run without changing them', function (): void {
    $originalBase = app()->basePath();
    $root = sys_get_temp_dir() . '/capell-upgrade-view-drift-' . bin2hex(random_bytes(8));
    File::makeDirectory($root . '/resources/views/vendor/capell-admin/components', 0755, true);
    File::makeDirectory($root . '/admin/resources/views/components', 0755, true);
    File::put($root . '/resources/views/vendor/capell-admin/components/example.blade.php', 'custom');
    File::put($root . '/admin/resources/views/components/example.blade.php', 'upstream fix');
    ResolveAdminViewDirectoryAction::mock()->shouldReceive('handle')->andReturn($root . '/admin/resources/views');
    app()->setBasePath($root);

    try {
        artisanCommand('capell:upgrade', ['--dry-run' => true])
            ->expectsOutputToContain('Review differing override: components/example.blade.php')
            ->assertSuccessful();
        expect(File::get($root . '/resources/views/vendor/capell-admin/components/example.blade.php'))->toBe('custom');
    } finally {
        app()->setBasePath($originalBase);
        File::deleteDirectory($root);
    }
});

it('names the package migrations and version change it knows about, and nothing it does not', function (): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => '1.2.0']);
    UpgradeLogEntry::query()->create([
        'type' => 'version_snapshot', 'key' => 'capell-app/core', 'package' => 'capell-app/core',
        'status' => 'recorded', 'ran_at' => now()->subDay(), 'meta' => ['to_version' => '1.1.0'],
    ]);
    $packagePath = sys_get_temp_dir() . '/capell-report-only-migration-' . uniqid();
    $migrationDirectory = $packagePath . '/database/migrations';
    mkdir($migrationDirectory, 0777, true);
    mkdir($packagePath . '/database/settings', 0777, true);
    file_put_contents($packagePath . '/database/settings/2099_01_01_000001_report_only_settings_fixture.php', "<?php\n");
    $migrationPath = $migrationDirectory . '/2099_01_01_000000_report_only_source_fixture.php';
    file_put_contents($migrationPath, "<?php\n\ndeclare(strict_types=1);\n");
    CapellCore::forcePackageInstalled('vendor/report-only-migration');
    CapellCore::registerPackage('vendor/report-only-migration', path: $packagePath);

    try {
        artisanCommand('capell:upgrade', ['--dry-run' => true])
            ->expectsOutputToContain('capell-app/core => 1.2.0 (was 1.1.0)')
            ->expectsOutputToContain('2099_01_01_000000_report_only_source_fixture')
            ->expectsOutputToContain('2099_01_01_000001_report_only_settings_fixture')
            ->doesntExpectOutputToContain('nknown')
            ->assertSuccessful();
    } finally {
        File::deleteDirectory($packagePath);
    }
});

it('audits manifest declarations without autoloading extension classes', function (): void {
    $originalInstalledVersions = InstalledVersions::getAllRawData()[0];
    $installedVersions = $originalInstalledVersions;
    $packagePath = sys_get_temp_dir() . '/capell-report-only-manifest-' . uniqid();
    $markerPath = $packagePath . '/autoloaded';
    mkdir($packagePath . '/src', 0777, true);
    file_put_contents($packagePath . '/composer.json', json_encode([
        'name' => 'capell-app/report-only-manifest',
        'autoload' => ['psr-4' => ['Vendor\\ReportOnly\\' => 'src/']],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($packagePath . '/capell.json', json_encode(capellManifestV3Array(
        name: 'capell-app/report-only-manifest',
        namespace: 'Vendor\\ReportOnly',
        providers: ['runtime' => ['Vendor\\ReportOnly\\SideEffectProvider']],
        overrides: ['capellApiVersion' => '^3.0'],
    ), JSON_THROW_ON_ERROR));
    file_put_contents($packagePath . '/src/SideEffectProvider.php', "<?php\nfile_put_contents('{$markerPath}', 'loaded');\n");
    $installedVersions['versions']['capell-app/report-only-manifest'] = [
        'pretty_version' => '1.0.0',
        'version' => '1.0.0.0',
        'reference' => null,
        'type' => 'library',
        'install_path' => $packagePath,
        'aliases' => [],
        'dev_requirement' => false,
    ];
    InstalledVersions::reload($installedVersions);

    try {
        artisanCommand('capell:upgrade', ['--dry-run' => true])
            ->expectsOutputToContain('capell-app/report-only-manifest: capellApiVersion does not include 1.1.0.')
            ->assertSuccessful();

        artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
            ->expectsOutputToContain('capell-app/report-only-manifest: capellApiVersion does not include 1.1.0.')
            ->assertFailed();

        expect(file_exists($markerPath))->toBeFalse();
    } finally {
        @unlink($packagePath . '/src/SideEffectProvider.php');
        @unlink($packagePath . '/capell.json');
        @unlink($packagePath . '/composer.json');
        @rmdir($packagePath . '/src');
        @rmdir($packagePath);
        InstalledVersions::reload($originalInstalledVersions);
    }
});

it('skips an installed package that has no manifest and still reports one it cannot read', function (?string $manifest, int $exit): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn([]);
    $original = InstalledVersions::getAllRawData()[0];
    $packagePath = sys_get_temp_dir() . '/capell-manifest-presence-' . uniqid();
    File::ensureDirectoryExists($packagePath);
    File::put($packagePath . '/composer.json', '{"name":"capell-app/manifest-presence"}');
    if ($manifest !== null) {
        File::put($packagePath . '/capell.json', $manifest);
    }

    $installed = $original;
    $installed['versions']['capell-app/manifest-presence'] = [
        'pretty_version' => '1.0.0', 'version' => '1.0.0.0', 'reference' => null, 'type' => 'library',
        'install_path' => $packagePath, 'aliases' => [], 'dev_requirement' => false,
    ];
    InstalledVersions::reload($installed);

    try {
        $command = artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true]);
        $manifest === null
            ? $command->doesntExpectOutputToContain('capell-app/manifest-presence')
            : $command->expectsOutputToContain('capell-app/manifest-presence: capell.json is unreadable JSON.');
        $command->assertExitCode($exit)->run();
    } finally {
        File::deleteDirectory($packagePath);
        InstalledVersions::reload($original);
    }
})->with([
    'no manifest' => [null, 0],
    'broken manifest' => ['{', 1],
]);

it('passes a strict dry run on a site that was never upgraded', function (): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => '1.2.0', 'capell-app/admin' => '1.2.0']);
    UpgradeLogEntry::query()->delete();

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('No version is recorded yet.')
        ->doesntExpectOutputToContain('no ledger entry')
        ->assertSuccessful();
});

it('still passes a strict dry run on a new site once the nightly activity count has run', function (): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => '1.2.0']);
    UpgradeLogEntry::query()->delete();

    artisanCommand('capell:activity:rollup')->assertSuccessful()->run();
    expect(UpgradeLogEntry::query()->pluck('type')->all())->toBe(['maintenance']);

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('No version is recorded yet.')
        ->assertSuccessful();
});

it('notes a package added since the last upgrade, and fails a strict dry run on a package that is gone or older', function (): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => '1.2.0', 'capell-app/blog' => '1.2.0']);
    UpgradeLogEntry::query()->delete();
    $record = static fn (string $package, string $version): UpgradeLogEntry => UpgradeLogEntry::query()->create([
        'type' => 'version_snapshot', 'key' => $package, 'package' => $package,
        'status' => 'recorded', 'ran_at' => now()->subDay(), 'meta' => ['to_version' => $version],
    ]);
    $record('capell-app/core', '1.2.0');
    UpgradeRun::query()->create(['status' => UpgradeRunStatus::Succeeded, 'dry_run' => false, 'started_at' => now()->subDay(), 'finished_at' => now()->subDay()]);

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('capell-app/blog => 1.2.0 — added since the last upgrade. The next one records its version.')
        ->doesntExpectOutputToContain('no ledger entry')
        ->assertSuccessful();

    $gone = $record('capell-app/gone', '1.2.0');

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('capell-app/gone — ledger package is absent from Composer.')
        ->assertFailed();

    $gone->delete();
    $record('capell-app/core', '1.3.0');

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('capell-app/core => 1.2.0 — downgrade from 1.3.0.')
        ->assertFailed();
});

it('fails a strict dry run when the last full upgrade stopped, whatever partial runs came after it', function (): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => '1.2.0', 'capell-app/blog' => '1.2.0']);
    UpgradeLogEntry::query()->delete();
    UpgradeLogEntry::query()->create([
        'type' => 'version_snapshot', 'key' => 'capell-app/core', 'package' => 'capell-app/core',
        'status' => 'recorded', 'ran_at' => now()->subDays(2), 'meta' => ['to_version' => '1.2.0'],
    ]);
    $run = static fn (UpgradeRunStatus $status, bool $onlyMigrations): UpgradeRun => UpgradeRun::query()->create([
        'status' => $status, 'dry_run' => false, 'options' => ['only_migrations' => $onlyMigrations],
        'started_at' => now()->subHour(), 'finished_at' => now()->subHour(),
    ]);
    $run(UpgradeRunStatus::Failed, false);
    $run(UpgradeRunStatus::Succeeded, true);

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('No full upgrade has finished with these packages')
        ->expectsOutputToContain('capell-app/blog => 1.2.0 — Composer package has no ledger entry.')
        ->assertFailed();

    $run(UpgradeRunStatus::Succeeded, false);

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('capell-app/blog => 1.2.0 — added since the last upgrade.')
        ->assertSuccessful();
});

it('fails a strict dry run when the last full upgrade had its steps declined, or the newest run of any kind stopped', function (): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => '1.2.0', 'capell-app/blog' => '1.2.0']);
    UpgradeLogEntry::query()->delete();
    UpgradeLogEntry::query()->create([
        'type' => 'version_snapshot', 'key' => 'capell-app/core', 'package' => 'capell-app/core',
        'status' => 'recorded', 'ran_at' => now()->subDays(2), 'meta' => ['to_version' => '1.2.0'],
    ]);
    $run = static fn (UpgradeRunStatus $status, bool $onlyMigrations): UpgradeRun => UpgradeRun::query()->create([
        'status' => $status, 'dry_run' => false, 'options' => ['only_migrations' => $onlyMigrations],
        'started_at' => now()->subHour(), 'finished_at' => now()->subHour(),
    ]);

    // A full run whose steps were declined ends well and records no version.
    RecordUpgradeRunEventAction::run(
        run: $run(UpgradeRunStatus::Succeeded, false),
        level: UpgradeRunEventLevel::Info,
        message: RunCapellUpgradeAction::VERSION_LEDGER_SKIPPED,
        stage: UpgradeStage::VersionLedger,
    );

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('No full upgrade has finished with these packages')
        ->doesntExpectOutputToContain('added since the last upgrade')
        ->assertFailed();

    $run(UpgradeRunStatus::Succeeded, false);

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('capell-app/blog => 1.2.0 — added since the last upgrade.')
        ->assertSuccessful();

    // Migrations that stopped half way are a stopped upgrade, though the run was of the migrations only.
    $run(UpgradeRunStatus::Failed, true);

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('No full upgrade has finished with these packages')
        ->assertFailed();

    // Run again and ended well: the full upgrade before it decides once more.
    $run(UpgradeRunStatus::Succeeded, true);

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('capell-app/blog => 1.2.0 — added since the last upgrade.')
        ->assertSuccessful();
});

it('fails a strict dry run when an upgrade started on the site and recorded no version', function (string $leftBehind): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => '1.2.0', 'capell-app/admin' => '1.2.0']);
    UpgradeLogEntry::query()->delete();

    if ($leftBehind === 'step') {
        UpgradeLogEntry::query()->create([
            'type' => 'step', 'key' => 'tests.step-that-failed', 'package' => 'capell-app/core',
            'status' => 'failed', 'ran_at' => now()->subHour(), 'meta' => ['output' => 'Stopped part-way.'],
        ]);
    } else {
        UpgradeRun::query()->create(['status' => UpgradeRunStatus::Failed, 'dry_run' => false, 'started_at' => now()->subHour(), 'finished_at' => now()->subHour()]);
    }

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('capell-app/core => 1.2.0 — Composer package has no ledger entry.')
        ->doesntExpectOutputToContain('No version is recorded yet.')
        ->assertFailed();
})->with([
    'a step that failed' => ['step'],
    'a run that stopped before it recorded versions' => ['run'],
]);

it('still passes a strict dry run on a new site after a preview or an upgrade that never started', function (): void {
    ResolveInstalledComposerVersionsAction::mock()->shouldReceive('handle')->andReturn(['capell-app/core' => '1.2.0']);
    UpgradeLogEntry::query()->delete();
    UpgradeRun::query()->create(['status' => UpgradeRunStatus::Succeeded, 'dry_run' => true, 'started_at' => now()->subHour(), 'finished_at' => now()->subHour()]);
    UpgradeRun::query()->create(['status' => UpgradeRunStatus::ManualRequired, 'dry_run' => false, 'finished_at' => now()->subHour()]);
    UpgradeRun::query()->create(['status' => UpgradeRunStatus::Queued, 'dry_run' => false, 'queued_at' => now()->subHour()]);

    artisanCommand('capell:upgrade', ['--dry-run' => true, '--strict' => true])
        ->expectsOutputToContain('No version is recorded yet.')
        ->assertSuccessful();
});

it('reports unknown version compatibility when the upgrade ledger is unavailable', function (): void {
    Schema::dropIfExists('capell_upgrade_log');

    artisanCommand('capell:upgrade', ['--dry-run' => true])
        ->expectsOutputToContain('Version-ledger compatibility is unknown')
        ->assertSuccessful();
});

it('--only-migrations skips upgrade steps', function (): void {
    artisanCommand('capell:upgrade', ['--only-migrations' => true, '--force' => true, '--no-clear-cache' => true])
        ->assertSuccessful();

    expect(CmdTrackedStep::$runs)->toBe(0)
        ->and(UpgradeLogEntry::query()->versionSnapshots()->count())->toBe(0);
});

it('does not record versions when interactive upgrade steps are declined', function (): void {
    artisanCommand('capell:upgrade', ['--skip-migrations' => true, '--no-clear-cache' => true])
        ->expectsConfirmation('Run the above upgrade steps?', 'no')
        ->assertSuccessful();

    // The version audit knows a run that recorded nothing by this stored event.
    $skipped = UpgradeRunEvent::query()
        ->where('stage', UpgradeStage::VersionLedger->value)
        ->where('message', RunCapellUpgradeAction::VERSION_LEDGER_SKIPPED);

    expect(CmdTrackedStep::$runs)->toBe(0)
        ->and(UpgradeLogEntry::query()->versionSnapshots()->count())->toBe(0)
        ->and($skipped->exists())->toBeTrue();
});

it('aborts when another upgrade holds the lock', function (): void {
    // The lock is held in the database, so simulating a concurrent upgrade means
    // taking the real lock rather than a cache lock.
    new DatabaseUpgradeLock()->acquire('capell:upgrade', 60);

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('Another upgrade is running')
        ->assertFailed();
});

it('aborts on detected downgrade without --force-downgrade', function (): void {
    UpgradeLogEntry::query()->create([
        'type' => 'version_snapshot', 'key' => 'capell-app/capell', 'package' => 'capell-app/capell',
        'status' => 'recorded', 'ran_at' => now()->subDay(),
        'meta' => ['to_version' => '99.0.0'],
    ]);

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('Downgrade detected')
        ->assertFailed();
});

it('re-runs an already applied step with --force-step', function (): void {
    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])->assertSuccessful();
    artisanCommand('capell:upgrade', [
        '--force' => true,
        '--no-clear-cache' => true,
        '--force-step' => ['core.cmd-tracked'],
    ])->assertSuccessful();

    expect(CmdTrackedStep::$runs)->toBe(2)
        ->and(UpgradeLogEntry::query()->steps()->where('key', 'core.cmd-tracked')->where('status', 'success')->count())->toBe(2);
});

it('shows what a step has to say, also when only the steps are run', function (): void {
    Page::factory()->count(2)->create();
    DB::table('pages')->update(['_lft' => 1, '_rgt' => 2]);

    expect(Artisan::call('capell:upgrade', ['--only-steps' => true, '--force' => true, '--no-clear-cache' => true]))->toBe(Command::SUCCESS)
        ->and(Artisan::output())->toContain('The page tree is right again');
});

it('fails when a forced step id is unknown', function (): void {
    artisanCommand('capell:upgrade', [
        '--force' => true,
        '--no-clear-cache' => true,
        '--force-step' => ['core.missing-step'],
    ])
        ->expectsOutputToContain('Unknown forced step id')
        ->assertFailed();
});

it('fails the pipeline when a scheduled step has an unsatisfied dependency', function (): void {
    app()->tag([MissingDependencyStep::class], 'capell.upgrade-steps');

    artisanCommand('capell:upgrade', ['--force' => true, '--skip-migrations' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('Missing dependency')
        ->assertFailed();

    expect(UpgradeLogEntry::query()->versionSnapshots()->count())->toBe(0);
});

it('does not record versions when a package upgrade command fails', function (): void {
    $packagePath = realpath(__DIR__ . '/../../fixtures/failing-upgrade-package');

    expect($packagePath)->toBeString();

    CapellCore::registerPackage(
        name: 'vendor/failing-upgrade-package',
        path: $packagePath,
    );

    artisanCommand('capell:upgrade', ['--force' => true, '--no-clear-cache' => true])
        ->expectsOutputToContain('per-package upgrade commands failed')
        ->assertFailed();

    // The lock is free again, so the upgrade can be run once the package is mended.
    expect(UpgradeLogEntry::query()->versionSnapshots()->count())->toBe(0)
        ->and(new DatabaseUpgradeLock()->isHeld('capell:upgrade'))->toBeFalse();
});

it('skips cache clearing by default instead of waiting for a late selection', function (): void {
    config(['capell.install.skip_optimize_clear' => false]);
    $cleared = false;
    Artisan::command('optimize:clear', function () use (&$cleared): int {
        $cleared = true;

        return Command::SUCCESS;
    })->describe('stub');

    artisanCommand('capell:upgrade', ['--skip-steps' => true])
        ->expectsOutputToContain('No cache selection provided')
        ->assertSuccessful();

    expect($cleared)->toBeFalse();
});

it('rejects strict mode without a dry run before starting an upgrade', function (): void {
    artisanCommand('capell:upgrade', ['--strict' => true, '--force' => true])
        ->expectsOutputToContain('--strict requires --dry-run.')
        ->assertFailed();

    expect(CmdTrackedStep::$runs)->toBe(0)
        ->and(UpgradeRun::query()->count())->toBe(0);
});

it('recovers an aliased pages migration without adopting the foreign pages table', function (): void {
    config()->set('capell.database.table_aliases.pages', 'content_pages');
    $foreignCount = DB::table('pages')->count();
    $migration = '2026_05_10_190832_12_create_pages_table';
    DB::table('migrations')->where('migration', $migration)->delete();

    artisanCommand('capell:upgrade', ['--force' => true, '--only-migrations' => true, '--no-clear-cache' => true])
        ->assertSuccessful();

    expect(Schema::hasTable('content_pages'))->toBeTrue()
        ->and(DB::table('pages')->count())->toBe($foreignCount)
        ->and(DB::table('migrations')->where('migration', $migration)->exists())->toBeTrue();
});

it('builds an upgrade plan with a prefixed Capell schema', function (): void {
    DB::table('capell_upgrade_log')->insert([
        'type' => 'version_snapshot', 'key' => 'capell-app/core', 'status' => 'success',
        'ran_at' => '2026-01-01 00:00:00', 'meta' => json_encode(['to_version' => '1.0.0']),
    ]);
    $copied = [];
    try {
        foreach (resolve(FindTableCollisionsAction::class)->planned([]) as $table) {
            if (! str_starts_with($table->configKey, 'capell.database.table_aliases.')) {
                continue;
            }

            if (! Schema::hasTable($table->name)) {
                continue;
            }

            $target = 'cms_' . $table->name;
            $grammar = DB::connection()->getQueryGrammar();
            DB::statement('CREATE TABLE ' . $grammar->wrap($target) . ' AS SELECT * FROM ' . $grammar->wrap($table->name));
            $copied[] = $target;
        }

        config()->set('capell.database.table_prefix', 'cms_');
        expect(ReadLatestInstalledVersionsAction::run(['capell-app/core']))->toBe(['capell-app/core' => '1.0.0']);
        artisanCommand('capell:upgrade', ['--dry-run' => true, '--force' => true, '--no-clear-cache' => true])->assertSuccessful();
    } finally {
        config()->set('capell.database.table_prefix', '');
        foreach ($copied as $table) {
            Schema::dropIfExists($table);
        }
    }
});
