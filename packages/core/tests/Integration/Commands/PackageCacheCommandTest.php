<?php

declare(strict_types=1);

use Capell\Core\Actions\BuildPackageCacheAction;
use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Bootstrap\PackageRegistryBootstrapper;
use Capell\Core\Support\Console\StoredCommandList;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\Manifest\Exceptions\InvalidManifestException;
use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Runtime\RuntimeRoleCachePaths;
use Capell\Core\Support\Runtime\RuntimeRoleProviderPolicy;
use Capell\Frontend\Support\View\ThemeChainResolver;
use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Process;

$packageCacheBootstrapPaths = new WeakMap;

beforeEach(function () use ($packageCacheBootstrapPaths): void {
    $originalBootstrapPath = $this->app->bootstrapPath();
    $isolatedBootstrapPath = storage_path('framework/testing/package-cache-bootstrap-' . bin2hex(random_bytes(6)));

    File::ensureDirectoryExists($isolatedBootstrapPath . '/cache');
    $this->app->useBootstrapPath($isolatedBootstrapPath);
    $packageCacheBootstrapPaths[$this] = [$originalBootstrapPath, $isolatedBootstrapPath];
});

afterEach(function () use ($packageCacheBootstrapPaths): void {
    [$originalBootstrapPath, $isolatedBootstrapPath] = $packageCacheBootstrapPaths[$this];

    $this->app->useBootstrapPath($originalBootstrapPath);
    File::deleteDirectory($isolatedBootstrapPath);
    unset($packageCacheBootstrapPaths[$this]);
});

it('capell:package-cache writes package and theme chain cache files', function (): void {
    $packageCachePath = $this->app->bootstrapPath('cache/capell-package-manifests.php');
    $themeCachePath = $this->app->bootstrapPath('cache/capell-theme-chain.php');
    $localAppThemeCachePath = $this->app->bootstrapPath('cache/capell-local-app-themes.php');
    $runtimePaths = resolve(RuntimeRoleCachePaths::class);

    Artisan::call('capell:package-cache');

    expect(file_exists($packageCachePath))->toBeTrue()
        ->and(file_exists($themeCachePath))->toBeTrue()
        ->and(file_exists($localAppThemeCachePath))->toBeTrue()
        ->and(file_exists($runtimePaths->metadata()))->toBeTrue();

    foreach (RuntimeRole::deploymentRoles() as $role) {
        expect(file_exists($runtimePaths->packages($role)))->toBeTrue()
            ->and(file_exists($runtimePaths->services($role)))->toBeTrue();
    }

    $publicPackages = require $runtimePaths->packages(RuntimeRole::Public);
    $publicServices = require $runtimePaths->services(RuntimeRole::Public);
    $policy = new RuntimeRoleProviderPolicy;
    $publicProviders = $publicServices['providers'];

    expect(array_values(array_intersect(array_keys($publicPackages), [
        'capell-app/admin',
        'capell-app/marketplace',
    ])))->toBe([])
        ->and(array_filter(
            $publicProviders,
            $policy->isAuthoringProvider(...),
        ))->toBe([])
        ->and($publicProviders)->not->toBe([]);

    $packages = require $packageCachePath;

    expect($packages['capell-app/core']['name'] ?? null)->toBe('capell-app/core');
});

// Bug caught: a site with every package could not build its first cache within PHP's usual 128 MB.
it('leaves the packages to a new process when this one has little memory left', function (bool $succeeds): void {
    $started = new ArrayObject;
    app()->instance(ProcessFactoryInterface::class, new readonly class($started, $succeeds) implements ProcessFactoryInterface
    {
        /** @param ArrayObject<int, array{command: string, names: bool}> $started */
        public function __construct(private ArrayObject $started, private bool $succeeds) {}

        public function make(array|string $command, ?string $cwd = null, ?array $environment = null): Process
        {
            $this->started->append([
                'command' => implode(' ', (array) $command),
                'names' => is_file(app()->bootstrapPath('cache/' . StoredCommandList::FILE)),
            ]);

            return new Process(['sh', '-c', $this->succeeds ? 'true' : 'echo no room left; false']);
        }
    });
    app()->forgetInstance(StoredCommandList::class);

    $limit = ini_get('memory_limit');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 20 * 1024 * 1024));

    try {
        if (! $succeeds) {
            expect(static fn () => resolve(BuildPackageCacheAction::class)->handle())->toThrow(RuntimeException::class, 'no room left');
        } else {
            resolve(BuildPackageCacheAction::class)->handle();
        }
    } finally {
        ini_set('memory_limit', $limit);
    }

    expect(array_column($started->getArrayCopy(), 'names'))->toBe([true])
        ->and(implode(' ', array_column($started->getArrayCopy(), 'command')))->toContain('capell:package-cache');
})->with(['it works' => [true], 'it does not' => [false]]);

it('capell:package-cache skips a listed provider whose file was deleted under an optimised classmap', function (): void {
    $missingProvider = 'App\\Providers\\DeletedPackageCacheProvider';
    $runtimePaths = resolve(RuntimeRoleCachePaths::class);
    file_put_contents($this->app->bootstrapPath('providers.php'), '<?php return ' . var_export([$missingProvider], return: true) . ';');

    foreach (ClassLoader::getRegisteredLoaders() as $loader) {
        $loader->addClassMap([$missingProvider => $this->app->bootstrapPath('DeletedPackageCacheProvider.php')]);
    }

    expect(Artisan::call('capell:package-cache'))->toBe(0)
        ->and((require $runtimePaths->services(RuntimeRole::Combined))['providers'])->not->toContain($missingProvider);
});

it('recovers from leaked placeholder cache content during the next bootstrap', function (): void {
    $cachePaths = [
        $this->app->bootstrapPath('cache/capell-package-manifests.php'),
        $this->app->bootstrapPath('cache/capell-theme-chain.php'),
        $this->app->bootstrapPath('cache/capell-local-app-themes.php'),
    ];

    foreach ($cachePaths as $cachePath) {
        file_put_contents($cachePath, '<?php return [];');
    }

    $runtimeServicesPath = $this->app->bootstrapPath('cache/capell-runtime/public/services.php');
    File::ensureDirectoryExists(dirname((string) $runtimeServicesPath));
    file_put_contents($runtimeServicesPath, '<?php return [];');

    expect(Artisan::call('capell:package-cache'))->toBe(0);

    $registry = resolve(CapellPackageRegistry::class);
    $registry->clear();

    resolve(PackageRegistryBootstrapper::class)->bootstrap();

    expect($registry->has('capell-app/core'))->toBeTrue()
        ->and(file_get_contents($cachePaths[0]))->not->toBe('<?php return [];');
});

it('PackageRegistryBootstrapper uses capell-package-manifests.php when present', function (): void {
    $cachePath = $this->app->bootstrapPath('cache/capell-package-manifests.php');

    file_put_contents(
        $cachePath,
        '<?php return ' . var_export([
            'vendor/cached-package' => capellManifestV3Array(
                name: 'vendor/cached-package',
                surfaces: ['frontend'],
            ),
        ], return: true) . ';',
    );

    resolve(PackageRegistryBootstrapper::class)->bootstrap();

    $registry = resolve(CapellPackageRegistry::class);

    @unlink($cachePath);

    expect($registry->has('vendor/cached-package'))->toBeTrue();
});

it('PackageRegistryBootstrapper preserves packages registered before core boots', function (): void {
    $registry = resolve(CapellPackageRegistry::class);
    $registry->registerPackage('vendor/early-package');

    resolve(PackageRegistryBootstrapper::class)->bootstrap();

    expect(resolve(CapellPackageRegistry::class))->toBe($registry)
        ->and($registry->getPackage('vendor/early-package')->name)->toBe('vendor/early-package');
});

it('ThemeChainResolver uses capell-theme-chain.php when present', function (): void {
    $cachePath = $this->app->bootstrapPath('cache/capell-theme-chain.php');

    file_put_contents($cachePath, '<?php return ["default" => ["/fake/views"]];');

    $registry = resolve(CapellPackageRegistry::class);
    $resolver = new ThemeChainResolver($registry, cachePath: $cachePath);

    $theme = Theme::factory()->make(['key' => 'default']);
    $paths = $resolver->resolve($theme);

    @unlink($cachePath);

    expect($paths)->toBe(['/fake/views']);
});

it('capell:package-cache:clear with --only-clear removes cache files and does not rebuild', function (): void {
    $packageCachePath = $this->app->bootstrapPath('cache/capell-package-manifests.php');
    $themeCachePath = $this->app->bootstrapPath('cache/capell-theme-chain.php');
    $localAppThemeCachePath = $this->app->bootstrapPath('cache/capell-local-app-themes.php');
    $runtimeCachePath = $this->app->bootstrapPath('cache/capell-runtime');

    file_put_contents($packageCachePath, '<?php return [];');
    file_put_contents($themeCachePath, '<?php return [];');
    file_put_contents($localAppThemeCachePath, '<?php return [];');
    File::ensureDirectoryExists($runtimeCachePath . '/public');
    file_put_contents($runtimeCachePath . '/public/services.php', '<?php return [];');

    Artisan::call('capell:package-cache:clear', ['--only-clear' => true]);

    expect(file_exists($packageCachePath))->toBeFalse()
        ->and(file_exists($themeCachePath))->toBeFalse()
        ->and(file_exists($localAppThemeCachePath))->toBeFalse()
        ->and(file_exists($runtimeCachePath))->toBeFalse();
});

it('capell:package-cache:clear without --only-clear rebuilds immediately, never leaving the cache missing', function (): void {
    $packageCachePath = $this->app->bootstrapPath('cache/capell-package-manifests.php');
    $themeCachePath = $this->app->bootstrapPath('cache/capell-theme-chain.php');
    $localAppThemeCachePath = $this->app->bootstrapPath('cache/capell-local-app-themes.php');
    $runtimeCachePath = $this->app->bootstrapPath('cache/capell-runtime');

    file_put_contents($packageCachePath, '<?php return [];');
    file_put_contents($themeCachePath, '<?php return [];');
    file_put_contents($localAppThemeCachePath, '<?php return [];');
    File::ensureDirectoryExists($runtimeCachePath . '/public');
    file_put_contents($runtimeCachePath . '/public/services.php', '<?php return [];');

    expect(Artisan::call('capell:package-cache:clear'))->toBe(0);

    // Not the stale placeholder content written above — the real rebuild ran.
    expect(file_exists($packageCachePath))->toBeTrue()
        ->and(file_get_contents($packageCachePath))->not->toBe('<?php return [];')
        ->and(file_exists($themeCachePath))->toBeTrue()
        ->and(file_exists($localAppThemeCachePath))->toBeTrue();
});

it('capell:package-cache:clear keeps the old cache for visitors until the new one is there', function (): void {
    $packageCachePath = $this->app->bootstrapPath('cache/capell-package-manifests.php');
    expect(Artisan::call('capell:package-cache'))->toBe(0);
    $before = File::get($packageCachePath);

    withPackageThatNamesAMissingProvider(function (): void {
        expect(fn (): int => Artisan::call('capell:package-cache:clear'))->toThrow(InvalidManifestException::class);
    });

    expect($packageCachePath)->toBeFile()
        ->and(File::get($packageCachePath))->toBe($before);
});

it('capell:package-cache:clear builds a missing cache in production, where the site cannot answer without it', function (): void {
    $environment = app()->environment();
    app()->instance('env', 'production');

    try {
        expect(Artisan::call('capell:package-cache:clear'))->toBe(0)
            ->and($this->app->bootstrapPath('cache/capell-package-manifests.php'))->toBeFile();
    } finally {
        app()->instance('env', $environment);
    }
});

it('capell:package-cache:clear succeeds when cache files are already absent', function (): void {
    foreach ([
        $this->app->bootstrapPath('cache/capell-package-manifests.php'),
        $this->app->bootstrapPath('cache/capell-theme-chain.php'),
        $this->app->bootstrapPath('cache/capell-local-app-themes.php'),
    ] as $cachePath) {
        if (file_exists($cachePath)) {
            @unlink($cachePath);
        }
    }

    File::deleteDirectory($this->app->bootstrapPath('cache/capell-runtime'));

    expect(Artisan::call('capell:package-cache:clear'))->toBe(0)
        ->and(Artisan::output())->toContain('No Capell package cache files found.');
});

it('builds theme inheritance view chains and rejects invalid theme ancestry', function (): void {
    $rootPath = storage_path('framework/testing/theme-cache-chain-' . uniqid());
    $basePath = $rootPath . '/base-theme';
    $childPath = $rootPath . '/child-theme';

    File::ensureDirectoryExists($basePath . '/resources/views');
    File::ensureDirectoryExists($childPath . '/resources/views');

    $base = packageCacheThemeManifest('vendor/base-theme', $basePath, themeKey: 'base');
    $child = packageCacheThemeManifest('vendor/child-theme', $childPath, extends: 'vendor/base-theme', themeKey: 'child');
    $themeKeyChild = packageCacheThemeManifest('vendor/theme-key-child', $childPath, extends: 'base', themeKey: 'theme-key-child');
    $missingParent = packageCacheThemeManifest('vendor/missing-parent-theme', $childPath, extends: 'vendor/missing-theme');
    $cycleBase = packageCacheThemeManifest('vendor/cycle-base', $basePath, extends: 'vendor/cycle-child');
    $cycleChild = packageCacheThemeManifest('vendor/cycle-child', $childPath, extends: 'vendor/cycle-base');

    $build = static function (CapellManifestData ...$manifests): void {
        BuildPackageCacheAction::run(array_column($manifests, null, 'name'));
    };

    try {
        $build($base, $child, $themeKeyChild);
        $chain = require $this->app->bootstrapPath('cache/capell-theme-chain.php');

        expect($chain['child'])->toBe([
            $childPath . '/resources/views',
            $basePath . '/resources/views',
        ])
            ->and($chain['theme-key-child'])->toBe([
                $childPath . '/resources/views',
                $basePath . '/resources/views',
            ]);

        expect(function () use ($build, $missingParent): void {
            $build($missingParent);
        })
            ->toThrow(OutOfBoundsException::class, 'extends missing package [vendor/missing-theme]');

        expect(function () use ($build, $cycleBase, $cycleChild): void {
            $build($cycleBase, $cycleChild);
        })
            ->toThrow(OutOfBoundsException::class, 'Theme inheritance cycle detected');
    } finally {
        File::deleteDirectory($rootPath);
    }
});

it('falls back to discovery when package cache returns invalid data', function (): void {
    $cachePath = $this->app->bootstrapPath('cache/capell-package-manifests.php');

    file_put_contents($cachePath, '<?php return "not an array";');
    $registry = resolve(CapellPackageRegistry::class);
    $registry->clear();

    resolve(PackageRegistryBootstrapper::class)->bootstrap();

    expect(file_exists($cachePath))->toBeFalse()
        ->and($registry->has('capell-app/core'))->toBeTrue();
});

it('falls back to discovery when package cache contains invalid php', function (): void {
    $cachePath = $this->app->bootstrapPath('cache/capell-package-manifests.php');

    file_put_contents($cachePath, '<?php this is not valid php');
    $registry = resolve(CapellPackageRegistry::class);
    $registry->clear();

    resolve(PackageRegistryBootstrapper::class)->bootstrap();

    expect(file_exists($cachePath))->toBeFalse()
        ->and($registry->has('capell-app/core'))->toBeTrue();
});

function packageCacheThemeManifest(string $name, string $installPath, ?string $extends = null, ?string $themeKey = null): CapellManifestData
{
    return CapellManifestData::fromArray(
        capellManifestV3Array(
            name: $name,
            surfaces: ['frontend'],
            overrides: array_filter([
                'kind' => 'theme',
                'extends' => $extends,
                'themeKey' => $themeKey,
            ], fn (mixed $value): bool => $value !== null),
        ),
        $installPath,
    );
}

it('keeps the lists the site runs on when a new one cannot be built', function (Closure $break): void {
    expect(Artisan::call('capell:package-cache'))->toBe(0);
    $files = fn (): array => collect(File::allFiles($this->app->bootstrapPath('cache')))
        ->filter(fn (SplFileInfo $file): bool => str_starts_with($file->getRelativePathname(), 'capell-'))
        ->mapWithKeys(fn (SplFileInfo $file): array => [$file->getRelativePathname() => File::get($file->getPathname())])
        ->all();
    $before = $files();
    $new = [
        ...resolve(ManifestLoader::class)->discover(),
        'vendor/new-theme' => packageCacheThemeManifest('vendor/new-theme', storage_path(), extends: $break($this->app)),
    ];

    expect(fn () => resolve(BuildPackageCacheAction::class)->handle($new))->toThrow(Exception::class)
        ->and($files())->toBe($before);

    $registry = resolve(CapellPackageRegistry::class);
    $registry->clear();

    resolve(PackageRegistryBootstrapper::class)->bootstrap();

    expect($registry->has('capell-app/core'))->toBeTrue()
        ->and($registry->has('vendor/new-theme'))->toBeFalse();
})->with([
    'a theme needs one that is not installed' => [fn (Application $app): string => 'vendor/missing-theme'],
    'a theme needs itself' => [fn (Application $app): string => 'vendor/new-theme'],
    'the application lists a provider that is none' => [function (Application $app): null {
        $app->make(Repository::class)->push('app.providers', stdClass::class);

        return null;
    }],
]);

it('lets a reader finish the list it has open while a new one is written', function (string $list): void {
    $path = $this->app->bootstrapPath('cache/' . $list);
    expect(Artisan::call('capell:package-cache'))->toBe(0);
    $whole = File::get($path);
    $reader = fopen($path, 'rb');
    $start = fread($reader, 10);

    resolve(BuildPackageCacheAction::class)->handle([
        'vendor/only-theme' => packageCacheThemeManifest('vendor/only-theme', storage_path()),
    ]);

    expect($start . stream_get_contents($reader))->toBe($whole)
        ->and(File::get($path))->not->toBe($whole);
    fclose($reader);
})->with(['capell-package-manifests.php', 'capell-theme-chain.php']);

/** @param Closure(): void $check */
function withPackageThatNamesAMissingProvider(Closure $check): void
{
    $root = storage_path('framework/testing/package-cache-provider-' . bin2hex(random_bytes(6)));
    File::ensureDirectoryExists($root);
    File::put($root . '/composer.json', '{"name":"vendor/typo","autoload":{"psr-4":{"Vendor\\\\Typo\\\\":"src/"}}}');
    File::put($root . '/capell.json', json_encode(capellManifestV3Array(name: 'vendor/typo', providers: ['metadata' => ['Vendor\\Typo\\Provider']]), JSON_THROW_ON_ERROR));

    $installed = InstalledVersions::getAllRawData()[0];
    $with = $installed;
    $with['versions']['vendor/typo'] = ['version' => '1.0.0.0', 'pretty_version' => '1.0.0', 'reference' => null, 'install_path' => $root, 'type' => 'library', 'aliases' => [], 'dev_requirement' => false];
    InstalledVersions::reload($with);

    try {
        $check();
    } finally {
        InstalledVersions::reload($installed);
        File::deleteDirectory($root);
    }
}

it('keeps the list that works when a new package names a provider it does not have', function (): void {
    // A listed package that cannot be loaded stops every request, so such a package must never get on the list.
    $list = $this->app->bootstrapPath('cache/capell-package-manifests.php');
    expect(Artisan::call('capell:package-cache'))->toBe(0);
    $before = File::get($list);

    withPackageThatNamesAMissingProvider(function (): void {
        expect(fn (): int => Artisan::call('capell:package-cache'))->toThrow(InvalidManifestException::class, 'Vendor\Typo\Provider cannot be resolved');
    });

    expect(File::get($list))->toBe($before);
});
