<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Core\Support\Bootstrap\PackageRegistryBootstrapper;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Tests\Support\ManifestBootstrapMetadataProvider;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\File;

/*
 * Composer deletes a package's files seconds before it writes its new class map, and Capell's list of packages is
 * built again only after that. Every request in between finds a listed package whose classes lead to files that are gone.
 */

const GONE_PACKAGE = 'vendor/gone';
const STAYING_PACKAGE = 'vendor/staying';

beforeEach(function (): void {
    $this->root = storage_path('framework/testing/listed-package-' . bin2hex(random_bytes(6)));
    $this->list = $this->root . '/bootstrap/cache/capell-package-manifests.php';
    File::ensureDirectoryExists(dirname($this->list));
    File::ensureDirectoryExists($this->root . '/vendor/composer');

    $this->loader = new ClassLoader($this->root . '/vendor');
    $this->loader->addClassMap([
        'GonePackage\GoneProvider' => $this->root . '/vendor/vendor/gone/src/GoneProvider.php',
        'GonePackage\GoneHealthCheck' => $this->root . '/vendor/vendor/gone/src/GoneHealthCheck.php',
    ]);
    $this->loader->register();

    $this->originalBootstrapPath = $this->app->bootstrapPath();
    $this->originalEnvironment = $this->app->environment();
    $this->console = new ReflectionProperty($this->app, 'isRunningInConsole');
    $this->originalConsole = $this->console->getValue($this->app);

    $this->app->useBootstrapPath($this->root . '/bootstrap');
    $this->app->instance('env', 'production');

    $this->console->setValue($this->app, false);
});

afterEach(function (): void {
    $this->loader->unregister();
    $this->app->useBootstrapPath($this->originalBootstrapPath);
    $this->app->instance('env', $this->originalEnvironment);

    $this->console->setValue($this->app, $this->originalConsole);
    File::deleteDirectory($this->root);
});

/** @param array<string, mixed> $gone */
function writePackageList(string $list, string $path, array $gone = []): void
{
    File::put($list, '<?php return ' . var_export([
        GONE_PACKAGE => [
            ...capellManifestV3Array(name: GONE_PACKAGE, providers: ['metadata' => ['GonePackage\GoneProvider']]),
            'installPath' => $path,
            ...$gone,
        ],
        STAYING_PACKAGE => capellManifestV3Array(
            name: STAYING_PACKAGE,
            providers: ['metadata' => [ManifestBootstrapMetadataProvider::class]],
        ),
    ], return: true) . ';');
}

it('answers a visitor and keeps the list when the files of a listed package are gone', function (array $gone, bool $manifestStillThere): void {
    $path = $this->root . '/vendor/composer/../vendor/gone';
    writePackageList($this->list, $path, $gone);
    $before = File::get($this->list);

    if ($manifestStillThere) {
        // The files go one after the other, so a request can also meet a package that is half gone.
        File::ensureDirectoryExists($this->root . '/vendor/vendor/gone');
        File::put($this->root . '/vendor/vendor/gone/capell.json', '{}');
    }

    resolve(PackageRegistryBootstrapper::class)->bootstrap();

    expect(File::exists($this->list))->toBeTrue()
        ->and(File::get($this->list))->toBe($before)
        ->and(CapellCore::hasPackage(GONE_PACKAGE))->toBe($manifestStillThere)
        ->and(resolve(CapellPackageRegistry::class)->has(GONE_PACKAGE))->toBe($manifestStillThere)
        ->and($this->app->providerIsLoaded('GonePackage\GoneProvider'))->toBeFalse()
        ->and(CapellCore::hasPackage(STAYING_PACKAGE))->toBeTrue()
        ->and($this->app->providerIsLoaded(ManifestBootstrapMetadataProvider::class))->toBeTrue()
        // A record would keep the package switched off after a removal that is undone.
        ->and(CapellExtension::query()->where('composer_name', GONE_PACKAGE)->exists())->toBeFalse();
})->with([
    'its health check' => [['healthChecks' => [['key' => 'gone', 'class' => 'GonePackage\GoneHealthCheck']]]],
    'its service provider' => [[]],
])->with(['all files gone' => false, 'half gone' => true]);

it('keeps a package that Composer has in another folder than the one listed', function (): void {
    // A site can be built in one folder and served from another. The list then names the first one.
    writePackageList($this->list, '/build/vendor/composer/../vendor/gone');
    File::ensureDirectoryExists($this->root . '/vendor/vendor/gone/src');
    File::put($this->root . '/vendor/vendor/gone/capell.json', '{}');
    File::put($this->root . '/vendor/vendor/gone/src/GoneProvider.php', '<?php namespace GonePackage; class GoneProvider extends \Illuminate\Support\ServiceProvider {}');
    File::put($this->root . '/vendor/composer/installed.php', '<?php return ' . var_export([
        'root' => ['name' => 'site/root', 'pretty_version' => '1.0.0', 'version' => '1.0.0.0', 'reference' => null, 'type' => 'project', 'install_path' => $this->root, 'aliases' => [], 'dev' => false],
        'versions' => [GONE_PACKAGE => ['pretty_version' => '1.0.0', 'version' => '1.0.0.0', 'reference' => null, 'type' => 'library', 'install_path' => $this->root . '/vendor/composer/../vendor/gone', 'aliases' => [], 'dev_requirement' => false]],
    ], return: true) . ';');

    resolve(PackageRegistryBootstrapper::class)->bootstrap();

    expect(CapellCore::hasPackage(GONE_PACKAGE))->toBeTrue()
        ->and($this->app->providerIsLoaded('GonePackage\GoneProvider'))->toBeTrue();
});

it('never deletes the list in production, not even a damaged one', function (bool $console): void {
    File::put($this->list, '<?php return "damaged";');
    $this->console->setValue($this->app, $console);

    if ($console) {
        resolve(PackageRegistryBootstrapper::class)->bootstrap();
    } else {
        expect(fn () => resolve(PackageRegistryBootstrapper::class)->bootstrap())
            ->toThrow(RuntimeException::class, 'Run [php artisan capell:package-cache]');
    }

    expect(File::get($this->list))->toBe('<?php return "damaged";');
})->with(['a visitor' => false, 'a scheduled command' => true]);
