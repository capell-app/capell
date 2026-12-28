<?php

declare(strict_types=1);

use Capell\Core\Actions\DeleteExtensionDataAction;
use Capell\Core\Actions\DeletePackageMigrationsAction;
use Capell\Core\Actions\DisablePackageAction;
use Capell\Core\Actions\UninstallPackageAction;
use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Enums\ExtensionDataDeletionEnum;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Events\PackageUninstalled;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Migration\MigrationFilesystem;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Runtime\RuntimeRoleCachePaths;
use Capell\Core\Tests\Support\Stubs\FakeMigrationFilesystem;
use Capell\Core\Tests\Support\UninstallPackageActionDataDeleter;
use Capell\Core\Tests\Support\UninstallPackageLifecycleAction;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 5) . '/tests/Support/InstallFilesystemLock.php';

beforeEach(function (): void {
    // An earlier test in this process may have left a package list behind, and a removal would build it again.
    new Filesystem()->delete(app()->bootstrapPath('cache/capell-package-manifests.php'));
    preserveTestbenchPackageManifestFilesDuringPackageRemoval();
});

it('uninstalls a package', function (): void {
    File::spy();

    CapellCore::registerPackage('vendor/package', PackageTypeEnum::Plugin, version: '^1.0');
    CapellCore::forcePackageInstalled('vendor/package');

    $package = new PackageData(
        name: 'vendor/package',
        type: PackageTypeEnum::Plugin,
        version: '^1.0',
        installed: true,
    );

    UninstallPackageAction::run($package);

    expect(CapellCore::isPackageInstalled('vendor/package'))->toBeFalse();
});

it('deletes installed extension metadata when a package is uninstalled', function (): void {
    CapellCore::registerPackage('vendor/tracked-package', PackageTypeEnum::Plugin, version: '1.2.3');
    CapellCore::markPackageInstalled('vendor/tracked-package');

    expect(CapellExtension::query()->where('composer_name', 'vendor/tracked-package')->exists())->toBeTrue();

    UninstallPackageAction::run(CapellCore::getPackage('vendor/tracked-package'));

    expect(CapellExtension::query()->where('composer_name', 'vendor/tracked-package')->exists())->toBeFalse();
});

it('deletes published package migrations when a package is uninstalled', function (): void {
    $packagePath = makeUninstallPackageWithMigrationFixture('vendor/migration-package');
    $sourceMigration = $packagePath . '/database/migrations/2026_05_10_190832_01_create_migration_package_table.php';
    $publishedMigration = database_path('migrations/2026_05_10_190832_01_create_migration_package_table.php');

    $filesystem = new FakeMigrationFilesystem([
        'glob' => [
            $packagePath . '/database/migrations/*.php' => [$sourceMigration],
            $packagePath . '/database/migrations/*.php.stub' => [],
        ],
        'fileExists' => [
            $publishedMigration => true,
        ],
    ]);

    app()->instance(MigrationFilesystemInterface::class, $filesystem);

    CapellCore::registerPackage('vendor/migration-package', PackageTypeEnum::Plugin, path: $packagePath, version: '1.0.0');
    CapellCore::markPackageInstalled('vendor/migration-package');

    UninstallPackageAction::run(CapellCore::getPackage('vendor/migration-package'));

    expect($filesystem->calls)->toContain(['delete', $publishedMigration]);
});

it('keeps blocked migration cleanup retryable before hooks data deletion and finalisation', function (bool $deleteData): void {
    $packagePath = makeUninstallPackageWithMigrationFixture('vendor/blocked-cleanup');
    $name = '2026_05_10_190832_01_create_migration_package_table.php';
    $published = database_path('migrations/' . $name);
    $overrides = [
        'glob' => [$packagePath . '/database/migrations/*.php' => [$packagePath . '/database/migrations/' . $name]],
        'fileExists' => [$published => true],
        'isWritable' => [dirname($published) => false],
        'delete' => [$published => false],
    ];
    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem($overrides));
    CapellCore::registerPackage('vendor/blocked-cleanup', serviceProviderClass: UninstallPackageActionDataDeleter::class, path: $packagePath);
    CapellCore::markPackageInstalled('vendor/blocked-cleanup');
    $package = CapellCore::getPackage('vendor/blocked-cleanup');
    $package->uninstallAction = UninstallPackageLifecycleAction::class;

    UninstallPackageLifecycleAction::$packages = [];
    UninstallPackageActionDataDeleter::$deletedPackages = [];
    Event::fake([PackageUninstalled::class]);

    expect(fn (): null => UninstallPackageAction::run($package, deleteData: $deleteData))
        ->toThrow(RuntimeException::class, 'database/migrations/' . $name);
    expect(CapellCore::isPackageInstalled($package->name))->toBeTrue()
        ->and(UninstallPackageLifecycleAction::$packages)->toBeEmpty()
        ->and(UninstallPackageActionDataDeleter::$deletedPackages)->toBeEmpty();
    Event::assertNotDispatched(PackageUninstalled::class);

    $overrides['delete'][$published] = true;
    $overrides['isWritable'][dirname($published)] = true;
    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem($overrides));
    UninstallPackageAction::run($package, deleteData: $deleteData);

    expect(CapellCore::isPackageInstalled($package->name))->toBeFalse()
        ->and(UninstallPackageLifecycleAction::$packages)->toHaveCount(1)
        ->and(UninstallPackageActionDataDeleter::$deletedPackages)->toBe($deleteData ? [$package->name] : []);
    Event::assertDispatchedTimes(PackageUninstalled::class, 1);

    $overrides['fileExists'][$published] = false;
    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem($overrides));
    $report = DeletePackageMigrationsAction::run($package);
    expect($report['blocked'])->toBe(0)->and($report['skipped'])->toBe(1);
})->with([false, true]);

it('keeps published migrations until uninstall hooks succeed', function (bool $hookFails, bool $deleteData): void {
    $packagePath = makeUninstallPackageWithMigrationFixture('vendor/hook-order');
    $originalDatabasePath = app()->databasePath();
    $databasePath = $packagePath . '/host-database';
    $name = '2026_05_10_190832_01_create_migration_package_table.php';
    File::ensureDirectoryExists($databasePath . '/migrations');
    File::copy($packagePath . '/database/migrations/' . $name, $databasePath . '/migrations/' . $name);
    app()->useDatabasePath($databasePath);
    app()->instance(MigrationFilesystemInterface::class, new MigrationFilesystem);

    $hook = new class($databasePath . '/migrations/' . $name, $hookFails) implements PackageLifecycleAction
    {
        public bool $sawPublishedMigration = false;

        public function __construct(private readonly string $migration, private readonly bool $fails) {}

        public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
        {
            $this->sawPublishedMigration = is_file($this->migration);
            throw_if($this->fails, RuntimeException::class, 'injected uninstall hook failure');
        }
    };
    app()->instance($hook::class, $hook);
    CapellCore::registerPackage('vendor/hook-order', serviceProviderClass: UninstallPackageActionDataDeleter::class, path: $packagePath);
    CapellCore::markPackageInstalled('vendor/hook-order');
    $package = CapellCore::getPackage('vendor/hook-order');
    $package->uninstallAction = $hook::class;

    UninstallPackageActionDataDeleter::$deletedPackages = [];
    Event::fake([PackageUninstalled::class]);

    try {
        if ($hookFails) {
            expect(fn (): null => UninstallPackageAction::run($package, deleteData: $deleteData))
                ->toThrow(RuntimeException::class, 'injected uninstall hook failure');
            expect(is_file($databasePath . '/migrations/' . $name))->toBeTrue()
                ->and(File::get($databasePath . '/migrations/' . $name))->toBe('<?php')
                ->and(UninstallPackageActionDataDeleter::$deletedPackages)->toBeEmpty();
            Event::assertNotDispatched(PackageUninstalled::class);
        } else {
            UninstallPackageAction::run($package, deleteData: $deleteData);
            expect(is_file($databasePath . '/migrations/' . $name))->toBeFalse();
            Event::assertDispatchedTimes(PackageUninstalled::class, 1);
        }

        expect($hook->sawPublishedMigration)->toBeTrue()
            ->and(CapellCore::isPackageInstalled($package->name))->toBe($hookFails);
    } finally {
        app()->useDatabasePath($originalDatabasePath);
        File::deleteDirectory($packagePath);
    }
})->with([[true, false], [true, true], [false, false], [false, true]]);

it('checks all migration deletion permissions before mutating files or running hooks', function (): void {
    $packagePath = makeUninstallPackageWithMigrationFixture('vendor/permission-preflight');
    $name = '2026_05_10_190832_01_create_migration_package_table.php';
    $filesystem = new FakeMigrationFilesystem([
        'glob' => [$packagePath . '/database/migrations/*.php' => [$packagePath . '/database/migrations/' . $name]],
        'fileExists' => [database_path('migrations/' . $name) => true],
        'isWritable' => [database_path('migrations') => false],
    ]);
    app()->instance(MigrationFilesystemInterface::class, $filesystem);
    CapellCore::registerPackage('vendor/permission-preflight', path: $packagePath);
    CapellCore::markPackageInstalled('vendor/permission-preflight');
    $package = CapellCore::getPackage('vendor/permission-preflight');
    $package->uninstallAction = UninstallPackageLifecycleAction::class;

    UninstallPackageLifecycleAction::$packages = [];

    expect(fn (): null => UninstallPackageAction::run($package))->toThrow(RuntimeException::class, 'database/migrations/' . $name);
    expect($filesystem->calls)->not->toContain(['delete', database_path('migrations/' . $name)])
        ->and(UninstallPackageLifecycleAction::$packages)->toBeEmpty()
        ->and(CapellCore::isPackageInstalled($package->name))->toBeTrue();
});

it('surfaces real migration cleanup failure and retries against installed state', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('Root ignores the directory permissions used to induce the real filesystem failure.');
    }

    $packagePath = makeUninstallPackageWithMigrationFixture('vendor/real-cleanup');
    $databasePath = $packagePath . '/host-database';
    $migrationsPath = $databasePath . '/migrations';
    $name = '2026_05_10_190832_01_create_migration_package_table.php';
    $published = $migrationsPath . '/' . $name;
    $originalDatabasePath = app()->databasePath();
    File::ensureDirectoryExists($migrationsPath);
    File::copy($packagePath . '/database/migrations/' . $name, $published);
    app()->useDatabasePath($databasePath);
    app()->instance(MigrationFilesystemInterface::class, new MigrationFilesystem);
    Schema::create('real_cleanup_examples', fn ($table) => $table->id());

    $hook = new class implements PackageLifecycleAction
    {
        public function handle(PackageData $package, array $arguments = [], ?ProgressReporter $reporter = null): void
        {
            Schema::drop('real_cleanup_examples');
        }
    };
    app()->instance($hook::class, $hook);
    CapellCore::registerPackage('vendor/real-cleanup', path: $packagePath);
    CapellCore::markPackageInstalled('vendor/real-cleanup');
    $package = CapellCore::getPackage('vendor/real-cleanup');
    $package->uninstallAction = $hook::class;

    try {
        chmod($migrationsPath, 0500);

        expect(fn (): null => UninstallPackageAction::run($package))
            ->toThrow(RuntimeException::class, 'database/migrations/' . $name);
        expect(is_file($published))->toBeTrue()
            ->and(Schema::hasTable('real_cleanup_examples'))->toBeTrue()
            ->and(CapellCore::isPackageInstalled($package->name))->toBeTrue();

        chmod($migrationsPath, 0700);
        UninstallPackageAction::run($package);

        expect(is_file($published))->toBeFalse()
            ->and(Schema::hasTable('real_cleanup_examples'))->toBeFalse()
            ->and(CapellCore::isPackageInstalled($package->name))->toBeFalse();
    } finally {
        chmod($migrationsPath, 0700);
        Schema::dropIfExists('real_cleanup_examples');
        app()->useDatabasePath($originalDatabasePath);
        File::deleteDirectory($packagePath);
    }
});

it('keeps extension data by default so reinstall can reuse it', function (): void {
    UninstallPackageActionDataDeleter::$deletedPackages = [];

    CapellCore::registerPackage(
        name: 'vendor/data-package',
        serviceProviderClass: UninstallPackageActionDataDeleter::class,
        version: '1.0.0',
    );
    CapellCore::markPackageInstalled('vendor/data-package');

    UninstallPackageAction::run(CapellCore::getPackage('vendor/data-package'));

    expect(UninstallPackageActionDataDeleter::$deletedPackages)->toBe([]);
});

it('allows uninstall to delete extension-owned data when requested', function (): void {
    UninstallPackageActionDataDeleter::$deletedPackages = [];

    CapellCore::registerPackage(
        name: 'vendor/data-package',
        serviceProviderClass: UninstallPackageActionDataDeleter::class,
        version: '1.0.0',
    );
    CapellCore::markPackageInstalled('vendor/data-package');

    UninstallPackageAction::run(CapellCore::getPackage('vendor/data-package'), deleteData: true);

    expect(UninstallPackageActionDataDeleter::$deletedPackages)->toBe(['vendor/data-package']);
});

it('runs a declared uninstall lifecycle action before marking the package uninstalled', function (): void {
    UninstallPackageLifecycleAction::$packages = [];
    CapellCore::registerPackage('vendor/lifecycle-package', PackageTypeEnum::Plugin, version: '1.0.0');
    $package = CapellCore::getPackage('vendor/lifecycle-package');
    $package->uninstallAction = UninstallPackageLifecycleAction::class;
    CapellCore::markPackageInstalled($package->name);

    UninstallPackageAction::run($package);

    expect(UninstallPackageLifecycleAction::$packages)->toBe([
        ['vendor/lifecycle-package', [], true],
    ]);
});

it('blocks uninstalling the active theme package', function (): void {
    $settings = resolve(ThemeStudioSettings::class);
    $settings->activeTheme = 'editorial';

    CapellCore::registerPackage('capell-app/theme-editorial', PackageTypeEnum::Theme, version: '1.0.0');
    $package = CapellCore::getPackage('capell-app/theme-editorial');
    $package->themeKey = 'editorial';
    CapellCore::markPackageInstalled($package->name);

    expect(fn (): null => UninstallPackageAction::run($package))
        ->toThrow(Exception::class, "cannot be uninstalled while theme 'editorial' is in use");

    expect(CapellCore::isPackageInstalled($package->name))->toBeTrue();
});

it('blocks uninstalling a theme selected by a site', function (): void {
    $package = installedThemePackageForUninstall('editorial');
    $theme = Theme::factory()->createOne(['key' => 'editorial']);
    Site::factory()->theme($theme)->createOne();

    expect(fn (): null => UninstallPackageAction::run($package))
        ->toThrow(Exception::class, '1 site(s), 0 layout(s), global active theme: no');

    expect(CapellCore::isPackageInstalled($package->name))->toBeTrue();
});

it('blocks uninstalling a theme selected by a layout', function (): void {
    $package = installedThemePackageForUninstall('editorial');
    $theme = Theme::factory()->createOne(['key' => 'editorial']);
    Layout::factory()->createOne(['theme_id' => $theme->getKey()]);

    expect(fn (): null => UninstallPackageAction::run($package))
        ->toThrow(Exception::class, '0 site(s), 1 layout(s), global active theme: no');

    expect(CapellCore::isPackageInstalled($package->name))->toBeTrue();
});

it('allows uninstalling an unused theme', function (): void {
    $package = installedThemePackageForUninstall('editorial');
    Theme::factory()->createOne(['key' => 'editorial']);

    UninstallPackageAction::run($package);

    expect(CapellCore::isPackageInstalled($package->name))->toBeFalse();
});

it('uninstalls trusted packages through the extension lifecycle', function (): void {
    $packagePath = makeUninstallComposerPackageFixture('capell-app/marketplace');

    CapellCore::registerPackage(
        name: 'capell-app/marketplace',
        path: $packagePath,
        version: '1.2.3',
    );

    UninstallPackageAction::run(CapellCore::getPackage('capell-app/marketplace'));
    CapellCore::removeCacheKey(CacheEnum::ExtensionUninstalledNames->value);

    expect(CapellExtension::query()->where('composer_name', 'capell-app/marketplace')->value('status'))->toBe(ExtensionStatusEnum::Uninstalled)
        ->and(CapellCore::isPackageInstalled('capell-app/marketplace'))->toBeFalse();
});

it('blocks trusted package uninstall when installed dependents exist', function (): void {
    $packagePath = makeUninstallComposerPackageFixture('capell-app/marketplace');

    CapellCore::registerPackage(
        name: 'capell-app/marketplace',
        path: $packagePath,
        version: '1.2.3',
    );
    CapellCore::registerPackage('vendor/marketplace-dependent', PackageTypeEnum::Plugin, version: '1.0.0');
    CapellCore::getPackage('vendor/marketplace-dependent')->requirements = ['capell-app/marketplace'];
    CapellCore::markPackageInstalled('vendor/marketplace-dependent');

    expect(fn (): null => UninstallPackageAction::run(CapellCore::getPackage('capell-app/marketplace')))
        ->toThrow(Exception::class, 'cannot be uninstalled because these installed extensions need it: vendor/marketplace-dependent.');
});

it('can disable a package without uninstalling it', function (): void {
    $composerName = 'vendor/disabled-package-' . bin2hex(random_bytes(4));
    $packagePath = makeUninstallComposerPackageFixture($composerName);

    try {
        CapellCore::registerPackage($composerName, path: $packagePath);
        CapellCore::markPackageInstalled($composerName);

        DisablePackageAction::run(CapellCore::getPackage($composerName));

        $extension = CapellExtension::query()
            ->where('composer_name', $composerName)
            ->first();
        $extension = expectPresent($extension);

        expect($extension)->not->toBeNull()
            ->and($extension->status)->toBe(ExtensionStatusEnum::Disabled)
            ->and(CapellCore::isPackageEnabled($composerName))->toBeFalse()
            ->and(CapellCore::isPackageAvailable($composerName))->toBeTrue();
    } finally {
        if (is_file($packagePath . '/composer.json')) {
            unlink($packagePath . '/composer.json');
        }

        if (is_dir($packagePath)) {
            rmdir($packagePath);
        }
    }
});

it('keeps a composer-discovered package uninstalled after extension cache refreshes', function (): void {
    $composerName = 'capell-app/agent-bridge-characterization-' . bin2hex(random_bytes(4));
    $packagePath = makeUninstallComposerPackageFixture($composerName);

    CapellCore::registerPackage(
        name: $composerName,
        path: $packagePath,
        version: '1.0.0',
    );
    CapellCore::markPackageInstalled($composerName);

    expect(CapellCore::isPackageInstalled($composerName))->toBeTrue();

    UninstallPackageAction::run(CapellCore::getPackage($composerName));
    CapellCore::clearExtensionCache();

    expect(CapellCore::isPackageInstalled($composerName))->toBeFalse();
});

it('removes the package files, and the data only when that was asked for as well', function (bool $deleteData): void {
    UninstallPackageActionDataDeleter::$deletedPackages = [];

    CapellCore::registerPackage('vendor/package', PackageTypeEnum::Plugin, version: '^1.0');
    /** @phpstan-ignore-next-line assign.propertyType (This test exercises the delete-data lifecycle contract, not provider booting.) */
    CapellCore::getPackage('vendor/package')->serviceProviderClass = UninstallPackageActionDataDeleter::class;
    CapellCore::forcePackageInstalled('vendor/package');
    bindSuccessfulComposerRemoveProcess('vendor/package');

    UninstallPackageAction::run(CapellCore::getPackage('vendor/package'), delete: true, deleteData: $deleteData);

    expect(CapellCore::isPackageInstalled('vendor/package'))->toBeFalse()
        ->and(UninstallPackageActionDataDeleter::$deletedPackages)->toBe($deleteData ? ['vendor/package'] : []);
})->with(['data too' => true, 'data kept' => false]);

it('deletes the data of an extension that is off once, and again only after it was installed again', function (): void {
    UninstallPackageActionDataDeleter::$deletedPackages = [];
    CapellExtension::query()->updateOrCreate(['composer_name' => 'capell-app/core'], ['status' => ExtensionStatusEnum::Enabled]);
    CapellCore::registerPackage(name: 'vendor/data-package', serviceProviderClass: UninstallPackageActionDataDeleter::class, version: '1.0.0');
    CapellCore::markPackageInstalled('vendor/data-package');
    $package = CapellCore::getPackage('vendor/data-package');

    UninstallPackageAction::run($package, deleteData: true);

    expect(DeleteExtensionDataAction::run($package))->toBe(ExtensionDataDeletionEnum::DeletedEarlier)
        ->and(UninstallPackageActionDataDeleter::$deletedPackages)->toHaveCount(1);

    // Installed again, so there can be new data, and this time it is kept.
    CapellCore::markPackageInstalled('vendor/data-package');
    UninstallPackageAction::run(CapellCore::getPackage('vendor/data-package'));

    expect(UninstallPackageActionDataDeleter::$deletedPackages)->toHaveCount(1)
        // Nobody may be told that this data is gone.
        ->and(DeleteExtensionDataAction::run($package))->toBe(ExtensionDataDeletionEnum::Deleted)
        ->and(UninstallPackageActionDataDeleter::$deletedPackages)->toHaveCount(2);
});

it('completes Capell lifecycle cleanup before deleting package files through Composer', function (): void {
    $packagePath = makeUninstallPackageWithMigrationFixture('vendor/package-lifecycle-order');
    $sourceMigration = $packagePath . '/database/migrations/2026_05_10_190832_01_create_migration_package_table.php';
    $publishedMigration = database_path('migrations/2026_05_10_190832_01_create_migration_package_table.php');

    $filesystem = new FakeMigrationFilesystem([
        'glob' => [
            $packagePath . '/database/migrations/*.php' => [$sourceMigration],
            $packagePath . '/database/migrations/*.php.stub' => [],
        ],
        'fileExists' => [
            $publishedMigration => true,
        ],
    ]);

    app()->instance(MigrationFilesystemInterface::class, $filesystem);

    CapellCore::registerPackage('vendor/package-lifecycle-order', PackageTypeEnum::Plugin, path: $packagePath, version: '1.0.0');
    CapellCore::markPackageInstalled('vendor/package-lifecycle-order');
    bindSuccessfulComposerRemoveProcess('vendor/package-lifecycle-order', function () use ($filesystem, $publishedMigration): void {
        expect(CapellExtension::query()->where('composer_name', 'vendor/package-lifecycle-order')->exists())->toBeFalse()
            ->and(CapellCore::isPackageInstalled('vendor/package-lifecycle-order'))->toBeFalse()
            ->and($filesystem->calls)->toContain(['delete', $publishedMigration]);
    });

    UninstallPackageAction::run(CapellCore::getPackage('vendor/package-lifecycle-order'), delete: true);
});

it('handles uninstall failures', function (): void {
    CapellCore::registerPackage('invalid/package', PackageTypeEnum::Plugin, version: '^0.0');
    // Not installed, so uninstall should fail
    $package = new PackageData(
        name: 'invalid/package',
        type: PackageTypeEnum::Plugin,
        version: '^0.0',
        installed: false,
    );

    expect(fn () => UninstallPackageAction::run($package))
        ->toThrow(Exception::class, 'is not installed');
});

it('fails if dependents exist', function (): void {
    // Register and install a package and a dependent
    CapellCore::registerPackage('vendor/package', PackageTypeEnum::Plugin, version: '^1.0');
    CapellCore::registerPackage('dependent/package', PackageTypeEnum::Plugin, version: '^1.0');
    CapellCore::getPackage('dependent/package')->requirements = ['vendor/package'];
    CapellCore::forcePackageInstalled('vendor/package');
    CapellCore::forcePackageInstalled('dependent/package');

    $package = new PackageData(
        name: 'vendor/package',
        type: PackageTypeEnum::Plugin,
        version: '^1.0',
        installed: true,
    );

    expect(fn () => UninstallPackageAction::run($package))
        ->toThrow(Exception::class, 'cannot be uninstalled because these installed extensions need it: dependent/package.');
});

it('leaves the removal ungated for an operator-triggered uninstall', function (): void {
    CapellCore::registerPackage('vendor/operator-removed-package', PackageTypeEnum::Plugin, version: '^1.0');
    CapellCore::markPackageInstalled('vendor/operator-removed-package');
    config()->set('capell.server_side_tooling', false);
    bindSuccessfulComposerRemoveProcess('vendor/operator-removed-package');

    UninstallPackageAction::run(CapellCore::getPackage('vendor/operator-removed-package'), delete: true);

    expect(CapellCore::isPackageInstalled('vendor/operator-removed-package'))->toBeFalse();
});

it('forwards the server-side-tooling gate to the Composer removal when the caller declares one', function (): void {
    CapellCore::registerPackage('vendor/web-removed-package', PackageTypeEnum::Plugin, version: '^1.0');
    CapellCore::markPackageInstalled('vendor/web-removed-package');
    config()->set('capell.server_side_tooling', false);

    $factory = Mockery::mock(ProcessFactoryInterface::class);
    $factory->shouldNotReceive('make');

    app()->instance(ProcessFactoryInterface::class, $factory);

    expect(fn (): null => UninstallPackageAction::run(
        CapellCore::getPackage('vendor/web-removed-package'),
        delete: true,
        requiresServerSideTooling: true,
    ))->toThrow(RuntimeException::class, 'CAPELL_SERVER_SIDE_TOOLING is disabled');
});

function makeUninstallComposerPackageFixture(string $composerName): string
{
    $packagePath = sys_get_temp_dir() . '/capell-uninstall-composer-package-' . bin2hex(random_bytes(8));
    mkdir($packagePath, 0777, true);

    file_put_contents(
        $packagePath . '/composer.json',
        json_encode(['name' => $composerName], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    );

    return $packagePath;
}

function installedThemePackageForUninstall(string $themeKey): PackageData
{
    $composerName = 'capell-app/theme-' . $themeKey;
    CapellCore::registerPackage($composerName, PackageTypeEnum::Theme, version: '1.0.0');
    $package = CapellCore::getPackage($composerName);
    $package->themeKey = $themeKey;
    CapellCore::markPackageInstalled($package->name);

    return $package;
}

function makeUninstallPackageWithMigrationFixture(string $composerName): string
{
    $packagePath = makeUninstallComposerPackageFixture($composerName);

    File::ensureDirectoryExists($packagePath . '/database/migrations');
    File::put(
        $packagePath . '/database/migrations/2026_05_10_190832_01_create_migration_package_table.php',
        '<?php',
    );

    return $packagePath;
}

function bindSuccessfulComposerRemoveProcess(string $packageName, ?Closure $beforeRun = null): void
{
    preserveTestbenchPackageManifestFilesDuringPackageRemoval();

    $process = Mockery::mock(Process::class);

    $process
        ->shouldReceive('setEnv')
        ->with(Mockery::type('array'))
        ->andReturnSelf();

    $process
        ->shouldReceive('setTimeout')
        ->with(600)
        ->andReturnSelf();

    $process
        ->shouldReceive('run')
        ->andReturnUsing(function () use ($beforeRun): int {
            $beforeRun?->__invoke();

            return 0;
        });

    $process
        ->shouldReceive('getErrorOutput')
        ->andReturn('');

    $process
        ->shouldReceive('getOutput')
        ->andReturn(sprintf('Package %s removed', $packageName));

    $process
        ->shouldReceive('isSuccessful')
        ->andReturnTrue();

    $factory = Mockery::mock(ProcessFactoryInterface::class);

    $factory
        ->shouldReceive('make')
        ->with([...capellComposerArgv(), 'remove', $packageName, '--no-interaction', '--no-scripts', '--no-plugins', '--no-audit', '--no-progress'], Mockery::type('string'))
        ->once()
        ->andReturn($process);

    app()->instance(ProcessFactoryInterface::class, $factory);
}

it('clears the saved routes when a package is turned off or removed', function (string $way): void {
    CapellCore::registerPackage('vendor/with-routes', PackageTypeEnum::Plugin, version: '1.0.0');
    CapellCore::markPackageInstalled('vendor/with-routes');
    $package = CapellCore::getPackage('vendor/with-routes');
    $routes = savedRoutesFiles(app()->getCachedRoutesPath());

    try {
        $way === 'disabled' ? DisablePackageAction::run($package) : UninstallPackageAction::run($package);

        expect($routes[0])->not->toBeFile();
    } finally {
        File::delete($routes);
    }
})->with(['disabled', 'uninstalled']);

it('clears the saved routes of every runtime role, whichever role turns the package off', function (string $way): void {
    CapellCore::registerPackage('vendor/with-routes', PackageTypeEnum::Plugin, version: '1.0.0');
    CapellCore::markPackageInstalled('vendor/with-routes');
    $package = CapellCore::getPackage('vendor/with-routes');
    $paths = new RuntimeRoleCachePaths(app());
    // This process runs as the authoring server of a site that saved its routes for each role.
    $_SERVER['APP_ROUTES_CACHE'] = $paths->routes(RuntimeRole::Authoring);
    $routes = savedRoutesFiles(...array_map($paths->routes(...), RuntimeRole::cases()));

    try {
        $way === 'disabled' ? DisablePackageAction::run($package) : UninstallPackageAction::run($package);

        expect(array_values(array_filter($routes, is_file(...))))->toBe([]);
    } finally {
        unset($_SERVER['APP_ROUTES_CACHE']);
        File::delete($routes);
    }
})->with(['disabled', 'uninstalled']);

it('names the saved routes it cannot clear, and still tells everybody the package is off', function (): void {
    Event::fake([PackageUninstalled::class]);
    CapellCore::registerPackage('vendor/with-routes', PackageTypeEnum::Plugin, version: '1.0.0');
    CapellCore::markPackageInstalled('vendor/with-routes');
    $public = new RuntimeRoleCachePaths(app())->routes(RuntimeRole::Public);
    $routes = savedRoutesFiles(app()->getCachedRoutesPath(), $public);
    Artisan::registerCommand(new ClosureCommand('route:clear', static fn (): int => 1));

    try {
        expect(static fn () => UninstallPackageAction::run(CapellCore::getPackage('vendor/with-routes')))
            ->toThrow(RuntimeException::class, $routes[0])
            ->and(CapellCore::isPackageInstalled('vendor/with-routes'))->toBeFalse()
            // One role's failure does not leave the others behind.
            ->and($public)->not->toBeFile();
        Event::assertDispatched(PackageUninstalled::class);
    } finally {
        File::delete($routes);
    }
});

/**
 * Saved route files where this application looks for them.
 *
 * @return non-empty-list<string>
 */
function savedRoutesFiles(string $path, string ...$others): array
{
    $paths = [$path, ...array_values($others)];

    foreach ($paths as $file) {
        File::ensureDirectoryExists(dirname($file));
        File::put($file, '<?php');
    }

    return $paths;
}
