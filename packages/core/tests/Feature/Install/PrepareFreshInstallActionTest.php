<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\PrepareFreshInstallAction;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\NullProgressReporter;
use Capell\Core\Tests\Support\HostMigrationIsolation;
use Capell\Core\Tests\Support\Install\CapturingFreshInstallProgressReporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->beforeApplicationDestroyed(HostMigrationIsolation::setUp(app()));
    $this->originalConnection = config('database.default');
    $this->freshDatabasePath = tempnam(sys_get_temp_dir(), 'capell-fresh-install-');

    config([
        'database.connections.fresh_install' => [
            'driver' => 'sqlite',
            'database' => $this->freshDatabasePath,
            'prefix' => '',
        ],
        'database.default' => 'fresh_install',
    ]);

    Schema::connection('fresh_install')->create('left_from_before', function (Blueprint $table): void {
        $table->id();
    });
});

afterEach(function (): void {
    config(['database.default' => $this->originalConnection]);
    DB::purge('fresh_install');
    File::delete($this->freshDatabasePath);
});

it('wipes the database without running migrations during fresh install preparation', function (): void {
    $reporter = new CapturingFreshInstallProgressReporter;

    PrepareFreshInstallAction::run($reporter);

    expect(Schema::connection('fresh_install')->getTables())->toBe([])
        ->and($reporter->lines)->toContain('Database refreshed.');
});

it('deletes published package migrations but keeps those of the application', function (): void {
    $packagePath = sys_get_temp_dir() . '/capell-fresh-install-package-' . bin2hex(random_bytes(8));
    $migrationName = '2026_05_10_190832_01_create_fresh_package_table.php';
    $publishedMigration = database_path('migrations/' . $migrationName);
    $applicationMigration = database_path('migrations/2026_01_01_000000_create_application_table.php');

    File::ensureDirectoryExists($packagePath . '/database/migrations');
    File::put($packagePath . '/database/migrations/' . $migrationName, '<?php declare(strict_types=1);');
    File::put($publishedMigration, '<?php declare(strict_types=1);');
    File::put($applicationMigration, '<?php declare(strict_types=1);');

    CapellCore::registerPackage('vendor/fresh-package', PackageTypeEnum::Plugin, path: $packagePath, version: '1.0.0');

    try {
        PrepareFreshInstallAction::run(new NullProgressReporter);

        expect(File::exists($publishedMigration))->toBeFalse()
            ->and(File::exists($applicationMigration))->toBeTrue();
    } finally {
        File::deleteDirectory($packagePath);
    }
});
