<?php

declare(strict_types=1);

use Capell\Core\Actions\BuildPackageCacheAction;
use Capell\Core\Actions\RemovePackageAction;
use Capell\Core\Support\Bootstrap\PackageRegistryBootstrapper;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Capell\Core\Support\Process\RuntimeBinaryResolver;
use Capell\Tests\Support\Fakes\FakeProcessFactory;
use Capell\Tests\Support\OwnedApplicationPaths;
use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Support\Facades\Route;

/**
 * A production web request may not work out the installed packages for itself, so the package cache has to be there
 * for every visitor who arrives before, while and after an extension is removed.
 */
beforeEach(function (): void {
    $this->paths = new OwnedApplicationPaths(app());
    app()->useBootstrapPath($this->paths->root . '/bootstrap');
    mkdir($this->paths->root . '/vendor/composer', recursive: true);
    file_put_contents($this->paths->root . '/vendor/composer/installed.json', '{"packages":[]}');
    $this->cachePath = $this->paths->root . '/bootstrap/cache/capell-package-manifests.php';
    $this->originalEnvironment = app()->environment();
    app()->instance('env', 'production');
    $this->processes = FakeProcessFactory::bind();
});

afterEach(function (): void {
    app()->instance('env', $this->originalEnvironment);
    $this->paths->restore();
});

/** @param list<string> $names */
function buildRemovalPackageCache(array $names): void
{
    BuildPackageCacheAction::run(collect($names)
        ->mapWithKeys(fn (string $name): array => [$name => CapellManifestData::fromArray(capellManifestV3Array(name: $name))])
        ->all());
}

/** @return list<string> the packages a visitor's request finds; it throws when the site cannot answer */
function packagesFoundByAVisitor(): array
{
    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $original = $console->getValue(app());
    $console->setValue(app(), false);
    resolve(CapellPackageRegistry::class)->clear();

    try {
        resolve(PackageRegistryBootstrapper::class)->bootstrap();

        return array_values(array_filter(
            array_keys(resolve(CapellPackageRegistry::class)->all()),
            fn (string $name): bool => str_starts_with($name, 'vendor/'),
        ));
    } finally {
        $console->setValue(app(), $original);
    }
}

/** @return list<string> */
function removalArgv(): array
{
    return [...capellComposerArgv(), 'remove', 'vendor/package', '--no-interaction', '--no-scripts', '--no-plugins', '--no-audit', '--no-progress'];
}

/** @return list<string> */
function freshPackageCacheArgv(): array
{
    return [...new RuntimeBinaryResolver()->php(), 'artisan', 'capell:package-cache', '--no-interaction'];
}

it('answers visitors before, while and after a package is removed', function (): void {
    buildRemovalPackageCache(['vendor/package', 'vendor/other']);
    $this->processes
        ->push(output: 'Package removed', onRun: function (): void {
            expect(packagesFoundByAVisitor())->toContain('vendor/other');
        })
        ->push(onRun: function (): void {
            expect(packagesFoundByAVisitor())->toContain('vendor/other');
            buildRemovalPackageCache(['vendor/other']);
        });

    RemovePackageAction::run('vendor/package');

    expect($this->processes->commands())->toBe([removalArgv(), freshPackageCacheArgv()])
        ->and(packagesFoundByAVisitor())->toBe(['vendor/other']);
});

it('keeps the site answering when the removal fails or is rolled back', function (bool $composerFails): void {
    buildRemovalPackageCache(['vendor/package', 'vendor/other']);
    $this->processes->push(exitCode: $composerFails ? 1 : 0, output: 'Composer ran');

    if (! $composerFails) {
        $this->processes->push(output: 'Packages put back');
    }

    $this->processes->push(onRun: function (): void {
        expect(packagesFoundByAVisitor())->toBe(['vendor/package', 'vendor/other']);
    });

    expect(fn (): array => RemovePackageAction::run('vendor/package', $composerFails ? null : static fn (): never => throw new RuntimeException('Finishing failed.')))
        ->toThrow(RuntimeException::class, $composerFails ? 'Composer could not complete the package removal.' : 'Finishing failed.');

    expect($this->processes->commands())->toHaveCount($composerFails ? 2 : 3)
        ->and($this->processes->commands()[$composerFails ? 1 : 2])->toBe(freshPackageCacheArgv())
        ->and(packagesFoundByAVisitor())->toBe(['vendor/package', 'vendor/other']);
})->with(['Composer fails' => true, 'a later step fails' => false]);

it('says which command to run when the package is gone but its cache could not be built again', function (): void {
    buildRemovalPackageCache(['vendor/package', 'vendor/other']);
    $this->processes->push(output: 'Package removed')->push(exitCode: 1, output: 'The cache folder is full.');

    expect(fn (): array => RemovePackageAction::run('vendor/package'))
        ->toThrow(RuntimeException::class, "Package 'vendor/package' was removed, but the Capell package cache could not be built again. Run php artisan capell:package-cache");

    // The removal itself is not undone, and visitors keep the cache that was there.
    expect($this->processes->commands())->toBe([removalArgv(), freshPackageCacheArgv()])
        ->and(packagesFoundByAVisitor())->toContain('vendor/other');
});

it('names both problems when the removal fails and the cache could not be built again', function (): void {
    buildRemovalPackageCache(['vendor/package']);
    $this->processes->push(exitCode: 1)->push(exitCode: 1);

    expect(fn (): array => RemovePackageAction::run('vendor/package'))
        ->toThrow(function (RuntimeException $exception): void {
            expect($exception->getMessage())->toContain('Composer could not complete the package removal.', 'php artisan capell:package-cache');
        });
});

it('keeps the health address answering while a package is removed, and lets it fail once the cache could not be built', function (bool $built): void {
    Route::get('/up', HealthCheck::class);
    config()->set('app.debug', false);
    buildRemovalPackageCache(['vendor/package', 'vendor/other']);
    $this->processes
        ->push(output: 'Package removed', onRun: function (): void {
            file_put_contents($this->paths->root . '/vendor/composer/installed.json', '{"packages":[],"dev":false}');
            $this->get('/up')->assertOk();
        })
        ->push(exitCode: $built ? 0 : 1, onRun: function () use ($built): void {
            $this->get('/up')->assertOk();
            $built && buildRemovalPackageCache(['vendor/other']);
        });

    rescue(fn (): array => RemovePackageAction::run('vendor/package'), report: false);

    $this->get('/up')->assertStatus($built ? 200 : 500);

    // A web server may hold the old files in memory for a moment longer, but not for good.
    expect(resolve(PackageCacheFreshness::class)->isRebuildExpected())->toBe($built);
    $this->travel(2)->minutes();
    expect(resolve(PackageCacheFreshness::class)->isRebuildExpected())->toBeFalse();
})->with(['the cache is built again' => true, 'the cache cannot be built' => false]);

it('does not hide a changed package list for longer than the removal may take', function (): void {
    Route::get('/up', HealthCheck::class);
    config()->set('app.debug', false);
    buildRemovalPackageCache(['vendor/package']);
    file_put_contents($this->paths->root . '/vendor/composer/installed.json', '{"packages":[],"dev":false}');
    resolve(PackageCacheFreshness::class)->expectRebuildWithin(60);

    $this->get('/up')->assertOk();
    $this->travel(61)->seconds();
    $this->get('/up')->assertStatus(500);
});

it('leaves the rebuild only the time that is left of the budget it was given', function (): void {
    buildRemovalPackageCache(['vendor/package']);
    $this->processes->byDefault(output: 'Done');

    RemovePackageAction::run('vendor/package', timeoutSeconds: 40);

    expect($this->processes->processes[1]->getTimeout())->toBeLessThanOrEqual(40.0)->toBeGreaterThan(30.0);
});

it('builds a missing cache in production only', function (string $environment, bool $builds): void {
    app()->instance('env', $environment);
    $this->processes->byDefault(output: 'Package removed');

    RemovePackageAction::run('vendor/package');

    expect($this->processes->commands())->toBe($builds ? [removalArgv(), freshPackageCacheArgv()] : [removalArgv()]);
})->with(['production' => ['production', true], "a developer's machine, which works it out per request" => ['local', false]]);
