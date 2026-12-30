<?php

declare(strict_types=1);

use Capell\Admin\Actions\Extensions\UninstallExtensionPackagesAction;
use Capell\Core\Actions\UninstallPackageAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionDataDeletionEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Migration\MigrationFilesystem;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Support\Stubs\FakeMigrationFilesystem;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    CapellCore::clearExtensionCache();
});

it('uninstalls registered packages in order and ignores unavailable package names', function (): void {
    CapellCore::registerPackage(name: 'vendor/dependent-extension', version: '1.0.0');
    CapellCore::markPackageInstalled('vendor/dependent-extension');
    CapellCore::registerPackage(name: 'vendor/base-extension', version: '1.0.0');
    CapellCore::markPackageInstalled('vendor/base-extension');

    $result = UninstallExtensionPackagesAction::run(
        ['vendor/dependent-extension', 'vendor/unavailable-extension', 'vendor/base-extension'],
        deletePackage: false,
        deleteData: false,
    );

    expect($result->successful)->toBeTrue()
        ->and($result->uninstalledPackageNames)->toBe(['vendor/dependent-extension', 'vendor/base-extension'])
        ->and($result->failedPackageName)->toBeNull()
        ->and($result->failureMessage)->toBeNull()
        ->and(CapellCore::isPackageInstalled('vendor/dependent-extension'))->toBeFalse()
        ->and(CapellCore::isPackageInstalled('vendor/base-extension'))->toBeFalse();
});

it('returns the failed package and message after preserving completed uninstalls', function (): void {
    $calls = new stdClass;
    $calls->packages = [];

    app()->bind(UninstallPackageAction::class, fn (): object => new readonly class($calls)
    {
        public function __construct(private stdClass $calls) {}

        public function handle(
            PackageData $package,
            bool $delete = false,
            bool $deleteData = false,
            bool $requiresServerSideTooling = false,
            ?Closure $onDataDeletion = null,
        ): void {
            $onDataDeletion?->__invoke($package->name === 'vendor/failing-extension' ? ExtensionDataDeletionEnum::Started : ExtensionDataDeletionEnum::Deleted);
            $this->calls->packages[] = [$package->name, $delete, $deleteData, $requiresServerSideTooling];

            throw_if($package->name === 'vendor/failing-extension', RuntimeException::class, 'Unable to uninstall failing extension.');
        }
    });

    CapellCore::registerPackage(name: 'vendor/completed-extension', version: '1.0.0');
    CapellCore::registerPackage(name: 'vendor/failing-extension', version: '1.0.0');

    $result = UninstallExtensionPackagesAction::run(
        ['vendor/completed-extension', 'vendor/failing-extension', 'vendor/unreached-extension'],
        deletePackage: true,
        deleteData: true,
        requiresServerSideTooling: true,
    );

    expect($result->successful)->toBeFalse()
        ->and($result->uninstalledPackageNames)->toBe(['vendor/completed-extension'])
        ->and($result->failedPackageName)->toBe('vendor/failing-extension')
        ->and($result->failureMessage)->not->toContain('Unable to uninstall failing extension.')
        // What is gone, and what may be gone, by name: the error does not say it.
        ->and($result->failureMessage)->toContain(__('capell-admin::message.extension_data_deleted', ['extensions' => 'vendor/completed-extension']))
        ->and($result->failureMessage)->toContain(__('capell-admin::message.extension_data_part_way', ['extensions' => 'vendor/failing-extension']))
        ->and($calls->packages)->toBe([
            ['vendor/completed-extension', true, true, true],
            ['vendor/failing-extension', true, true, true],
        ]);
});

it('returns actionable blocked migration cleanup without marking the admin uninstall successful', function (): void {
    $path = '/fixture/blocked-extension';
    $name = '2026_09_23_create_example.php';
    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem([
        'glob' => [$path . '/database/migrations/*.php' => [$path . '/database/migrations/' . $name]],
        'fileExists' => [database_path('migrations/' . $name) => true],
        'delete' => [database_path('migrations/' . $name) => false],
    ]));
    CapellCore::registerPackage('vendor/blocked-extension', path: $path);
    CapellCore::markPackageInstalled('vendor/blocked-extension');

    $result = UninstallExtensionPackagesAction::run(['vendor/blocked-extension'], deletePackage: false, deleteData: false);

    expect($result->successful)->toBeFalse()
        ->and($result->uninstalledPackageNames)->toBeEmpty()
        ->and($result->failureMessage)->toContain('database/migrations/' . $name, 'php artisan capell:extension-uninstall vendor/blocked-extension')
        ->and(CapellCore::isPackageInstalled('vendor/blocked-extension'))->toBeTrue();
});

it('surfaces a real migration cleanup failure and allows the admin uninstall to retry', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('Root ignores the directory permissions used to induce the real filesystem failure.');
    }

    $root = sys_get_temp_dir() . '/capell-admin-uninstall-' . bin2hex(random_bytes(8));
    $packagePath = $root . '/package';
    $databasePath = $root . '/database';
    $source = $packagePath . '/database/migrations/2026_09_28_create_real_cleanup.php';
    $published = $databasePath . '/migrations/' . basename($source);
    $originalDatabasePath = app()->databasePath();
    File::ensureDirectoryExists(dirname($source));
    File::ensureDirectoryExists(dirname($published));
    File::put($source, '<?php');
    File::copy($source, $published);
    app()->useDatabasePath($databasePath);
    app()->instance(MigrationFilesystemInterface::class, new MigrationFilesystem);
    CapellCore::registerPackage('vendor/real-admin-cleanup', path: $packagePath);
    CapellCore::markPackageInstalled('vendor/real-admin-cleanup');

    try {
        chmod(dirname($published), 0500);
        $failed = UninstallExtensionPackagesAction::run(['vendor/real-admin-cleanup'], false, false);

        expect($failed->successful)->toBeFalse()
            ->and($failed->failureMessage)->toContain('database/migrations/' . basename($published))
            ->and(is_file($published))->toBeTrue()
            ->and(CapellCore::isPackageInstalled('vendor/real-admin-cleanup'))->toBeTrue();

        chmod(dirname($published), 0700);
        $retried = UninstallExtensionPackagesAction::run(['vendor/real-admin-cleanup'], false, false);

        expect($retried->successful)->toBeTrue()
            ->and($retried->uninstalledPackageNames)->toBe(['vendor/real-admin-cleanup'])
            ->and(is_file($published))->toBeFalse()
            ->and(CapellCore::isPackageInstalled('vendor/real-admin-cleanup'))->toBeFalse();
    } finally {
        chmod(dirname($published), 0700);
        app()->useDatabasePath($originalDatabasePath);
        File::deleteDirectory($root);
    }
});
