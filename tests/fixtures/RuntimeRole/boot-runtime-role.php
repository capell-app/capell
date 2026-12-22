<?php

declare(strict_types=1);

use Capell\Core\Providers\CapellServiceProvider;
use Capell\Core\Support\Runtime\ComposerInstallIdentity;
use Capell\Core\Support\Runtime\RuntimeRoleBootstrap;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Capell\Tests\Fixtures\RuntimeRole\Filament\AuthoringRuntimeRoleProvider;
use Capell\Tests\Fixtures\RuntimeRole\FrontendPreviewRuntimeRoleProvider;
use Capell\Tests\Fixtures\RuntimeRole\RuntimeRoleOrderingProvider;
use Carbon\CarbonImmutable;
use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Bootstrap\RegisterFacades;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Support\Env;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$role = $argv[1] ?? 'combined';
$fixtureState = $argv[2] ?? null;
$useStaleGeneratedManifests = $fixtureState === 'stale';
$useCustomProviders = $fixtureState === 'custom';
$useResolvedApplication = $fixtureState === 'resolved';
// A host that sets the role but never calls RuntimeRoleBootstrap: only Core's own provider registers.
$useUnbootstrappedHost = in_array($fixtureState, ['unbootstrapped', 'unbootstrapped-doctor'], true);
$useRemovedDevPackage = str_starts_with((string) $fixtureState, 'dev-package-removed');
$basePath = sys_get_temp_dir() . '/capell-runtime-role-boot-' . bin2hex(random_bytes(6));
$files = new Filesystem;
$files->ensureDirectoryExists($basePath . '/bootstrap/cache');
$files->ensureDirectoryExists($basePath . '/config');
$providers = [
    FrontendPreviewRuntimeRoleProvider::class,
    AuthoringRuntimeRoleProvider::class,
    RuntimeRoleOrderingProvider::class,
];
$files->put(
    $basePath . '/bootstrap/providers.php',
    '<?php return ' . var_export($useCustomProviders ? [] : $providers, true) . ';',
);

if ($useStaleGeneratedManifests) {
    $files->ensureDirectoryExists($basePath . '/bootstrap/cache/capell-runtime/public');
    $files->put(
        $basePath . '/bootstrap/cache/packages.php',
        '<?php return ' . var_export([
            'vendor/stale-runtime-package' => ['providers' => $providers],
        ], true) . ';',
    );
    $files->put(
        $basePath . '/bootstrap/cache/capell-runtime/public/packages.php',
        '<?php return ' . var_export([
            'vendor/stale-runtime-package' => ['providers' => $providers],
        ], true) . ';',
    );
    $files->put(
        $basePath . '/bootstrap/cache/capell-runtime/public/providers.php',
        '<?php return ' . var_export($providers, true) . ';',
    );
    $files->put(
        $basePath . '/bootstrap/cache/capell-runtime/public/config.php',
        '<?php return ' . var_export([
            'app' => [
                'aliases' => [],
                'debug' => false,
                'env' => 'testing',
                'providers' => $providers,
                'timezone' => 'UTC',
            ],
        ], true) . ';',
    );
}

if (is_string($fixtureState) && str_starts_with($fixtureState, 'app-list-')) {
    // The generated copy records one app provider list; bootstrap/providers.php then changes, or
    // names a class whose file is gone while an optimised Composer classmap still points at it.
    $missingProvider = 'App\\Providers\\MissingRuntimeRoleProvider';
    [$generatedList, $currentList] = match ($fixtureState) {
        'app-list-provider-added' => [[FrontendPreviewRuntimeRoleProvider::class], [FrontendPreviewRuntimeRoleProvider::class, RuntimeRoleOrderingProvider::class]],
        'app-list-authoring-provider-added' => [[FrontendPreviewRuntimeRoleProvider::class], [FrontendPreviewRuntimeRoleProvider::class, AuthoringRuntimeRoleProvider::class]],
        'app-list-provider-deleted' => [[...$providers, $missingProvider], $providers],
        'app-list-class-missing' => [[...$providers, $missingProvider], [...$providers, $missingProvider]],
        'app-list-config-cached', 'app-list-no-manifest', 'app-list-half-written-manifest', 'app-list-half-written-list' => [[FrontendPreviewRuntimeRoleProvider::class], $providers],
        default => throw new InvalidArgumentException(sprintf('Unknown app provider list state [%s].', $fixtureState)),
    };
    foreach (ClassLoader::getRegisteredLoaders() as $loader) {
        $loader->addClassMap([$missingProvider => $basePath . '/app/Providers/MissingRuntimeRoleProvider.php']);
    }

    $export = static fn (array $value): string => '<?php return ' . var_export($value, true) . ';';
    $runtimePath = $basePath . '/bootstrap/cache/capell-runtime';
    $files->ensureDirectoryExists($runtimePath . '/' . $role);
    $files->put($runtimePath . '/' . $role . '/providers.php', $export($generatedList));
    $files->put($runtimePath . '/' . $role . '/services.php', $export([
        'providers' => $generatedList,
        'eager' => $generatedList,
        'deferred' => [],
        'when' => [],
    ]));
    $files->put($runtimePath . '/manifest.php', $export([
        'schema_version' => 1,
        'bootstrap_providers_sha256' => hash('sha256', $export($generatedList)),
    ]));
    $files->put($basePath . '/bootstrap/providers.php', $export($currentList));

    if ($fixtureState === 'app-list-config-cached') {
        // The cached configuration already holds the full list; reading the source file fails the boot.
        $files->put($runtimePath . '/' . $role . '/config.php', $export(['app' => [
            'aliases' => [],
            'debug' => false,
            'env' => 'testing',
            'providers' => $currentList,
            'timezone' => 'UTC',
        ]]));
        $files->put($basePath . '/bootstrap/providers.php', "<?php throw new RuntimeException('The provider list was read.');");
    } elseif ($fixtureState === 'app-list-no-manifest') {
        $files->delete($runtimePath . '/manifest.php');
    } elseif ($fixtureState === 'app-list-half-written-manifest') {
        $files->put($runtimePath . '/manifest.php', "<?php return ['bootstrap_providers_sha256' => '");
    } elseif ($fixtureState === 'app-list-half-written-list') {
        $files->put($runtimePath . '/manifest.php', $export(['bootstrap_providers_sha256' => hash('sha256', $export($currentList))]));
        $files->put($runtimePath . '/' . $role . '/providers.php', '<?php return [');
    }
}

if ($useRemovedDevPackage) {
    // Caches generated while a dev-only package was installed, followed by
    // `composer install --no-dev`, which rewrites installed.json without it.
    // Variants: the cache identity was never recorded, the rewrite preserved an
    // old mtime (rsync/artifact unpack), or it landed in the same second and size.
    $devProviders = [...$providers, 'Laravel\\Boost\\BoostServiceProvider'];
    $devPackages = [
        'laravel/boost' => ['providers' => ['Laravel\\Boost\\BoostServiceProvider']],
        'vendor/live-runtime-package' => ['providers' => $providers],
    ];
    $installedPath = $basePath . '/vendor/composer/installed.json';
    $installedJson = static fn (array $packages): string => json_encode(['packages' => $packages], JSON_THROW_ON_ERROR);
    $livePackage = [
        'name' => 'vendor/live-runtime-package',
        'extra' => ['laravel' => ['providers' => $providers]],
    ];
    $devPackage = [
        'name' => 'laravel/boost',
        'extra' => ['laravel' => ['providers' => ['Laravel\\Boost\\BoostServiceProvider']]],
    ];
    $files->ensureDirectoryExists($basePath . '/vendor/composer');
    $files->ensureDirectoryExists($basePath . '/bootstrap/cache/capell-runtime/public');
    $files->put($installedPath, $installedJson([$livePackage, $devPackage]));
    $installedMtime = $fixtureState === 'dev-package-removed-same-second' ? CarbonImmutable::now()->getTimestamp() : CarbonImmutable::now()->subHours(1)->getTimestamp();
    touch($installedPath, $installedMtime);

    $identity = new ComposerInstallIdentity($files, $basePath);
    $snapshot = $identity->snapshot();
    $generated = [
        $basePath . '/bootstrap/cache/packages.php' => $devPackages,
        $basePath . '/bootstrap/cache/capell-runtime/public/packages.php' => $devPackages,
        $basePath . '/bootstrap/cache/capell-runtime/public/services.php' => [
            'providers' => $devProviders,
            'eager' => $devProviders,
            'deferred' => [],
            'when' => [],
        ],
    ];
    foreach ($generated as $path => $contents) {
        $files->put($path, '<?php return ' . var_export($contents, true) . ';');
        touch($path, CarbonImmutable::now()->getTimestamp());
    }

    if ($fixtureState !== 'dev-package-removed') {
        $identity->record($basePath . '/bootstrap/cache/capell-runtime/source-install-identity.php', $snapshot);
        $identity->record($basePath . '/bootstrap/cache/capell-runtime/public/install-identity.php', $snapshot);
    }

    // composer install --no-dev: the dev package leaves installed.json.
    $removed = $installedJson([$livePackage]);
    $current = $installedJson([$livePackage, $devPackage]);

    if ($fixtureState === 'dev-package-removed-same-second') {
        // Same byte length and same mtime second as the recorded install set.
        $removed = str_pad($removed, strlen($current));
        $files->put($installedPath, $removed);
        touch($installedPath, $installedMtime);
    } else {
        $files->put($installedPath, $removed);
        // Preserved (or older) mtime: the caches are newer than installed.json.
        touch($installedPath, CarbonImmutable::now()->subHours(2)->getTimestamp());
    }
}

// The console command the bootstrap should see, for example config:cache.
$fixtureCommand = getenv('RUNTIME_ROLE_FIXTURE_COMMAND');

if (is_string($fixtureCommand) && $fixtureCommand !== '') {
    $_SERVER['argv'] = ['artisan', $fixtureCommand];
}

// A cache path the caller passes as {base}/... is placed inside this fixture's application,
// as a real process environment value, so the bootstrap cannot overwrite it.
foreach (['APP_CONFIG_CACHE', 'APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE'] as $cacheVariable) {
    $cacheValue = getenv($cacheVariable);

    if (is_string($cacheValue) && str_starts_with($cacheValue, '{base}/')) {
        $cacheValue = $basePath . substr($cacheValue, strlen('{base}'));
        putenv($cacheVariable . '=' . $cacheValue);
        $_ENV[$cacheVariable] = $_SERVER[$cacheVariable] = $cacheValue;
    }
}

try {
    RegisterProviders::flushState();
    Env::getRepository()->set('CAPELL_RUNTIME_ROLE', $role);

    $application = $useCustomProviders
        ? Application::configure(basePath: $basePath)->withProviders($providers)->create()
        : new Application($basePath);
    if ($useUnbootstrappedHost) {
        if ($fixtureState === 'unbootstrapped-doctor') {
            $_SERVER['argv'] = ['artisan', 'capell:doctor'];
        }

        $application->bootstrapWith([
            LoadEnvironmentVariables::class,
            LoadConfiguration::class,
            RegisterFacades::class,
        ]);
        // Core's provider registers the role during its own registration; calling that step
        // directly avoids needing the whole framework provider graph for this fixture.
        new ReflectionMethod(CapellServiceProvider::class, 'registerRuntimeRole')
            ->invoke(new CapellServiceProvider($application));

        echo json_encode(['registered' => true], JSON_THROW_ON_ERROR);

        return;
    }

    if ($useResolvedApplication) {
        $application->bootstrapWith([
            LoadEnvironmentVariables::class,
            LoadConfiguration::class,
        ]);
        RuntimeRoleBootstrap::configureResolvedApplication($application);
        $application->bootstrapWith([
            RegisterFacades::class,
            RegisterProviders::class,
            BootProviders::class,
        ]);
    } else {
        RuntimeRoleBootstrap::configure($application);
        $application->bootstrapWith([
            LoadEnvironmentVariables::class,
            LoadConfiguration::class,
            RegisterFacades::class,
            RegisterProviders::class,
            BootProviders::class,
        ]);
    }

    $selection = $application->make(RuntimeRoleResolver::class)->selection();
    $loadedProviders = array_keys(array_filter(
        $application->getLoadedProviders(),
        static fn (bool $loaded): bool => $loaded,
    ));
    $configuredProviders = $application->make(Repository::class)->get('app.providers', []);
    $servicesManifest = is_file($application->getCachedServicesPath())
        ? require $application->getCachedServicesPath()
        : [];

    echo json_encode([
        'role' => $selection->role->value,
        'valid' => $selection->valid,
        'loaded_providers' => $loadedProviders,
        'config_cache' => $application->getCachedConfigPath(),
        'packages_cache' => $application->getCachedPackagesPath(),
        'services_cache' => $application->getCachedServicesPath(),
        'routes_cache' => $application->getCachedRoutesPath(),
        'events_cache' => $application->getCachedEventsPath(),
        'package_manifest' => $application->make(PackageManifest::class)::class,
        'configured_provider_count' => is_array($configuredProviders) ? count($configuredProviders) : null,
        'configured_provider_unique_count' => is_array($configuredProviders) ? count(array_unique($configuredProviders)) : null,
        'services_providers' => is_array($servicesManifest['providers'] ?? null) ? $servicesManifest['providers'] : [],
        'services_provider_count' => is_array($servicesManifest['providers'] ?? null) ? count($servicesManifest['providers']) : null,
        'services_provider_unique_count' => is_array($servicesManifest['providers'] ?? null) ? count(array_unique($servicesManifest['providers'])) : null,
    ], JSON_THROW_ON_ERROR);
} catch (RuntimeException $runtimeException) {
    echo json_encode(['error' => $runtimeException->getMessage(), 'exception' => $runtimeException::class], JSON_THROW_ON_ERROR);
} finally {
    RegisterProviders::flushState();
    $files->deleteDirectory($basePath);
}
