<?php

declare(strict_types=1);

use Capell\Core\Actions\RemovePackageAction;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Tests\Support\Stubs\FakeMigrationFilesystem;
use Capell\Core\Tests\Support\UninstallExtensionCommandDataDeleter;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    CapellCore::clearPackages();
    UninstallExtensionCommandDataDeleter::$deletedPackages = [];
});

afterEach(function (): void {
    CapellCore::clearPackages();
});

it('uninstalls one named extension without deleting extension data by default', function (): void {
    CapellCore::registerPackage(
        name: 'vendor/example-extension',
        serviceProviderClass: UninstallExtensionCommandDataDeleter::class,
    );
    CapellCore::forcePackageInstalled('vendor/example-extension');

    artisanCommand('capell:extension-uninstall', [
        'extension' => 'vendor/example-extension',
    ])->assertSuccessful();

    expect(CapellCore::isPackageInstalled('vendor/example-extension'))->toBeFalse()
        ->and(UninstallExtensionCommandDataDeleter::$deletedPackages)->toBe([]);
});

it('refreshes cached filament menu components after uninstalling an extension', function (): void {
    $cachedPanelPath = base_path('bootstrap/cache/filament/panels/admin.php');

    File::ensureDirectoryExists(dirname($cachedPanelPath));
    File::put($cachedPanelPath, '<?php return ["resources" => ["Vendor\\\\Example\\\\AdminResource"]];');

    CapellCore::registerPackage('vendor/example-extension');
    CapellCore::forcePackageInstalled('vendor/example-extension');

    artisanCommand('capell:extension-uninstall', [
        'extension' => 'vendor/example-extension',
    ])->assertSuccessful();

    expect(File::exists($cachedPanelPath))->toBeFalse();
});

it('can delete extension data during command uninstall', function (): void {
    CapellCore::registerPackage(
        name: 'vendor/example-extension',
        serviceProviderClass: UninstallExtensionCommandDataDeleter::class,
    );
    CapellCore::forcePackageInstalled('vendor/example-extension');

    artisanCommand('capell:extension-uninstall', [
        'extension' => 'vendor/example-extension',
        '--delete-data' => true,
    ])->assertSuccessful();

    expect(UninstallExtensionCommandDataDeleter::$deletedPackages)->toBe(['vendor/example-extension']);
});

it('says what became of the data, also when Composer cannot remove the package', function (bool $hasStep, string $told): void {
    CapellCore::registerPackage(
        name: 'vendor/example-extension',
        serviceProviderClass: $hasStep ? UninstallExtensionCommandDataDeleter::class : null,
    );
    CapellCore::forcePackageInstalled('vendor/example-extension');
    RemovePackageAction::mock()->shouldReceive('handle')->once()->andThrow(new RuntimeException('The disk is full.'));
    $output = new BufferedOutput;

    expect(fn (): int => Artisan::call('capell:extension-uninstall', ['extension' => 'vendor/example-extension', '--delete-package' => true], $output))
        ->toThrow(RuntimeException::class, 'The disk is full.')
        ->and($output->fetch())->toContain($told);
})->with([
    'deleted' => [true, 'has been deleted'],
    'the extension has no step for it' => [false, 'was not deleted'],
]);

it('rejects default non-interactive runs without an extension or all flag', function (): void {
    CapellCore::registerPackage('vendor/example-extension');
    CapellCore::forcePackageInstalled('vendor/example-extension');

    $exitCode = Artisan::call('capell:extension-uninstall', [
        '--no-interaction' => true,
    ]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('Pass an extension package name or use --all.');
});

it('can dry run package deletion and data deletion', function (): void {
    CapellCore::registerPackage('vendor/example-extension');
    CapellCore::forcePackageInstalled('vendor/example-extension');

    artisanCommand('capell:extension-uninstall', [
        'extension' => 'vendor/example-extension',
        '--delete-package' => true,
        '--dry-run' => true,
    ])
        ->expectsOutput('Would uninstall vendor/example-extension and delete extension data and remove the Composer package')
        ->assertSuccessful();
});

it('reports blocked migration paths and the exact retry command without claiming success', function (): void {
    $path = '/fixture/blocked-extension';
    $name = '2026_09_23_create_example.php';
    app()->instance(MigrationFilesystemInterface::class, new FakeMigrationFilesystem([
        'glob' => [$path . '/database/migrations/*.php' => [$path . '/database/migrations/' . $name]],
        'fileExists' => [database_path('migrations/' . $name) => true],
        'delete' => [database_path('migrations/' . $name) => false],
    ]));
    CapellCore::registerPackage('vendor/blocked-extension', path: $path);
    CapellCore::forcePackageInstalled('vendor/blocked-extension');

    $exitCode = Artisan::call('capell:extension-uninstall', ['extension' => 'vendor/blocked-extension', '--delete-data' => true]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('database/migrations/' . $name, 'php artisan capell:extension-uninstall vendor/blocked-extension --delete-data');

    expect(CapellCore::isPackageInstalled('vendor/blocked-extension'))->toBeTrue();
});

it('says which extensions still need it, without a stack trace or a logged error', function (): void {
    Exceptions::fake();
    CapellCore::registerPackage('vendor/shared-extension');
    CapellCore::registerPackage('vendor/dependent-extension');
    CapellCore::getPackage('vendor/dependent-extension')->requirements = ['vendor/shared-extension'];
    CapellCore::forcePackageInstalled('vendor/shared-extension');
    CapellCore::forcePackageInstalled('vendor/dependent-extension');

    // The whole command line, because that is what prints and reports what a command throws.
    $exitCode = Artisan::handle(
        new ArrayInput(['command' => 'capell:extension-uninstall', 'extension' => 'vendor/shared-extension', '--no-interaction' => true]),
        $output = new BufferedOutput,
    );

    expect($exitCode)->toBe(1)
        ->and($output->fetch())->toContain('vendor/shared-extension cannot be uninstalled because these installed extensions need it: vendor/dependent-extension. Uninstall those first')
        ->not->toContain('Exception')
        ->and(CapellCore::isPackageInstalled('vendor/shared-extension'))->toBeTrue();
    Exceptions::assertNothingReported();
});

it('says which command to run and fails when the package cache could not be built after the package was removed', function (string $kind): void {
    $paths = new OwnedApplicationPaths(app());
    app()->useBootstrapPath($paths->root . '/bootstrap');
    $environment = app()->environment();
    app()->instance('env', 'production');
    FakeProcessFactory::bind()->push(output: 'Package removed')->push(exitCode: 1);
    CapellCore::registerPackage('vendor/example-extension', serviceProviderClass: UninstallExtensionCommandDataDeleter::class, path: $paths->root);
    CapellCore::forcePackageInstalled('vendor/example-extension');
    CapellCore::getPackage('vendor/example-extension')->kind = $kind;

    try {
        $exitCode = Artisan::call('capell:extension-uninstall', ['extension' => 'vendor/example-extension', '--delete-package' => true]);
    } finally {
        app()->instance('env', $environment);
        $paths->restore();
    }

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain("Package 'vendor/example-extension' was removed", 'php artisan capell:package-cache')
        // The package is gone, so the rest of the uninstall is finished as well.
        ->and(CapellCore::isPackageInstalled('vendor/example-extension'))->toBeFalse()
        ->and(UninstallExtensionCommandDataDeleter::$deletedPackages)->toBe(['vendor/example-extension']);
})->with(['plugin', 'bundle']);
