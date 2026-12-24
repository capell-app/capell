<?php

declare(strict_types=1);

use Capell\Core\Enums\RuntimeRole;
use Capell\Core\Support\Runtime\RuntimeRolePackageManifest;
use Capell\Core\Support\Runtime\RuntimeRoleProviderPolicy;
use Capell\Tests\Fixtures\RuntimeRole\Filament\AuthoringRuntimeRoleProvider;
use Capell\Tests\Fixtures\RuntimeRole\FrontendPreviewRuntimeRoleProvider;
use Capell\Tests\Fixtures\RuntimeRole\RuntimeRoleOrderingProvider;
use Composer\Autoload\ClassLoader;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

it('selects role-specific provider graphs before Laravel registers providers', function (): void {
    $combined = bootRuntimeRoleFixture('combined');
    $public = bootRuntimeRoleFixture('public');
    $authoring = bootRuntimeRoleFixture('authoring');

    expect($combined['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class, AuthoringRuntimeRoleProvider::class, RuntimeRoleOrderingProvider::class)
        ->and($authoring['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class, AuthoringRuntimeRoleProvider::class, RuntimeRoleOrderingProvider::class)
        ->and($public['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class)
        ->not->toContain(AuthoringRuntimeRoleProvider::class)
        ->toContain(RuntimeRoleOrderingProvider::class)
        ->and($public['package_manifest'])->toBe(RuntimeRolePackageManifest::class)
        ->and($combined['services_cache'])->not->toBe($public['services_cache'])
        ->and($public['services_cache'])->not->toBe($authoring['services_cache']);

    foreach ([$combined, $public, $authoring] as $result) {
        expect($result['configured_provider_count'])->toBe($result['configured_provider_unique_count'])
            ->and($result['services_provider_count'])->toBe($result['services_provider_unique_count']);

        foreach (['config_cache', 'packages_cache', 'services_cache', 'routes_cache', 'events_cache'] as $cache) {
            expect($result[$cache])->toContain('/capell-runtime/' . $result['role'] . '/');
        }
    }
});

it('falls back safely to combined while retaining an invalid role diagnostic', function (): void {
    $result = bootRuntimeRoleFixture('not-a-role');

    expect($result['role'])->toBe('combined')
        ->and($result['valid'])->toBeFalse()
        ->and($result['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class, AuthoringRuntimeRoleProvider::class, RuntimeRoleOrderingProvider::class);
});

it('re-filters stale generated manifests before public provider registration', function (): void {
    $result = bootRuntimeRoleFixture('public', 'stale');

    expect($result['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class)
        ->not->toContain(AuthoringRuntimeRoleProvider::class);
});

it('loads a provider added to bootstrap/providers.php after the manifests were generated', function (string $role): void {
    $result = bootRuntimeRoleFixture($role, 'app-list-provider-added');

    expect($result['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class, RuntimeRoleOrderingProvider::class)
        ->and($result['services_providers'])->toContain(RuntimeRoleOrderingProvider::class);
})->with(['combined', 'public', 'authoring']);

it('boots when a listed provider was removed or its class does not exist', function (string $state): void {
    $result = bootRuntimeRoleFixture('combined', $state);

    expect($result['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class, AuthoringRuntimeRoleProvider::class, RuntimeRoleOrderingProvider::class)
        ->and($result['services_providers'])->not->toContain('App\\Providers\\MissingRuntimeRoleProvider');
})->with([
    'removed from the list and deleted' => 'app-list-provider-deleted',
    'still listed, but the class does not exist' => 'app-list-class-missing',
]);

it('keeps an authoring provider added after the manifests were generated out of the public role', function (): void {
    expect(bootRuntimeRoleFixture('public', 'app-list-authoring-provider-added')['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class)
        ->not->toContain(AuthoringRuntimeRoleProvider::class)
        ->and(bootRuntimeRoleFixture('authoring', 'app-list-authoring-provider-added')['loaded_providers'])
        ->toContain(AuthoringRuntimeRoleProvider::class);
});

it('ignores a damaged provider list copy left by an earlier version', function (): void {
    expect(bootRuntimeRoleFixture('public', 'app-list-damaged-old-copy')['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class, RuntimeRoleOrderingProvider::class)
        ->not->toContain(AuthoringRuntimeRoleProvider::class);
});

it('filters a cached configuration for the role without reading the provider list', function (): void {
    expect(bootRuntimeRoleFixture('public', 'app-list-config-cached'))
        ->not->toHaveKey('error')
        ->loaded_providers->toContain(FrontendPreviewRuntimeRoleProvider::class, RuntimeRoleOrderingProvider::class)
        ->loaded_providers->not->toContain(AuthoringRuntimeRoleProvider::class);
});

it('boots after a dev-only package disappears from the Composer install set', function (string $state): void {
    $result = bootRuntimeRoleFixture('public', $state);

    expect($result['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class)
        ->not->toContain('Laravel\\Boost\\BoostServiceProvider')
        ->and($result['services_providers'])->not->toContain('Laravel\\Boost\\BoostServiceProvider');
})->with([
    'identity never recorded' => 'dev-package-removed',
    'mtime older than the cache (preserved by rsync)' => 'dev-package-removed-preserved-mtime',
    'rewritten in the same second and size' => 'dev-package-removed-same-second',
]);

it('derives the package manifest in memory when a stale cache cannot be rewritten', function (): void {
    $base = sys_get_temp_dir() . '/capell-readonly-manifest-' . bin2hex(random_bytes(6));
    $cache = $base . '/bootstrap/cache';
    $files = new Filesystem;
    $files->ensureDirectoryExists($cache . '/capell-runtime/public');
    $files->ensureDirectoryExists($base . '/vendor/composer');

    $stale = '<?php return ' . var_export(['laravel/boost' => ['providers' => ['Laravel\\Boost\\BoostServiceProvider']]], true) . ';';
    $files->put($cache . '/packages.php', $stale);
    $files->put($cache . '/capell-runtime/public/packages.php', $stale);
    $files->put($base . '/vendor/composer/installed.json', json_encode(['packages' => [[
        'name' => 'vendor/live',
        'extra' => ['laravel' => ['providers' => [FrontendPreviewRuntimeRoleProvider::class]]],
    ]]], JSON_THROW_ON_ERROR));

    foreach ([$cache . '/capell-runtime/public', $cache . '/capell-runtime', $cache] as $directory) {
        chmod($directory, 0555);
    }

    try {
        $manifest = new RuntimeRolePackageManifest(
            $files,
            $base,
            $cache . '/capell-runtime/public/packages.php',
            $cache . '/packages.php',
            RuntimeRole::Public,
            new RuntimeRoleProviderPolicy,
        );

        expect($manifest->providers())
            ->toContain(FrontendPreviewRuntimeRoleProvider::class)
            ->not->toContain('Laravel\\Boost\\BoostServiceProvider');
    } finally {
        foreach ([$cache, $cache . '/capell-runtime', $cache . '/capell-runtime/public'] as $directory) {
            chmod($directory, 0755);
        }

        $files->deleteDirectory($base);
    }
});

it('leaves out a discovered provider only while its class cannot be loaded', function (bool $fileGone): void {
    $base = sys_get_temp_dir() . '/capell-composer-at-work-' . bin2hex(random_bytes(6));
    $cache = $base . '/bootstrap/cache';
    $provider = 'ComposerAtWork' . bin2hex(random_bytes(4)) . '\\Provider';
    $files = new Filesystem;
    $files->ensureDirectoryExists($base . '/vendor/composer');
    $files->put($base . '/vendor/composer/installed.json', json_encode(['packages' => [[
        'name' => 'vendor/at-work',
        'extra' => ['laravel' => ['providers' => [$provider, FrontendPreviewRuntimeRoleProvider::class]]],
    ]]], JSON_THROW_ON_ERROR));
    $manifest = static fn (): RuntimeRolePackageManifest => new RuntimeRolePackageManifest(
        $files,
        $base,
        $cache . '/capell-runtime/public/packages.php',
        $cache . '/packages.php',
        RuntimeRole::Public,
        new RuntimeRoleProviderPolicy,
    );
    // A removal leaves a class map that names a deleted file. Putting a package back leaves one that does not name it yet.
    $loader = new ClassLoader;
    $loader->addClassMap($fileGone ? [$provider => $base . '/Provider.php'] : []);
    $loader->register();

    try {
        // The first request writes the list again and the second one reads it.
        expect($manifest()->providers())->toBe([FrontendPreviewRuntimeRoleProvider::class])
            ->and($manifest()->providers())->toBe([FrontendPreviewRuntimeRoleProvider::class]);

        $files->put($base . '/Provider.php', '<?php namespace ' . Str::before($provider, '\\') . '; class Provider extends \Illuminate\Support\ServiceProvider {}');
        $loader->unregister();
        $loader = new ClassLoader;
        $loader->addClassMap([$provider => $base . '/Provider.php']);
        $loader->register();

        expect($manifest()->providers())->toBe([$provider, FrontendPreviewRuntimeRoleProvider::class]);
    } finally {
        $loader->unregister();
        $files->deleteDirectory($base);
    }
})->with(['its file is gone' => true, 'the class map does not name it yet' => false]);

it('preserves and filters ApplicationBuilder providers when the bootstrap manifest is empty', function (): void {
    $combined = bootRuntimeRoleFixture('combined', 'custom');
    $public = bootRuntimeRoleFixture('public', 'custom');

    expect($combined['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class, AuthoringRuntimeRoleProvider::class, RuntimeRoleOrderingProvider::class)
        ->and($public['loaded_providers'])
        ->toContain(FrontendPreviewRuntimeRoleProvider::class)
        ->not->toContain(AuthoringRuntimeRoleProvider::class)
        ->toContain(RuntimeRoleOrderingProvider::class);
});

it('configures custom application factories after environment and configuration are resolved', function (): void {
    $result = bootRuntimeRoleFixture('combined', 'resolved');

    expect($result['package_manifest'])->toBe(RuntimeRolePackageManifest::class);

    foreach (['config_cache', 'packages_cache', 'services_cache', 'routes_cache', 'events_cache'] as $cache) {
        expect($result[$cache])->toContain('/capell-runtime/combined/');
    }
});

it('boots the actual Testbench runtime-role bootstrap before provider registration', function (): void {
    $result = bootRuntimeRoleTestbenchFixture('public');

    expect($result['role'])->toBe('public')
        ->and($result['ordering_registered'])->toBeTrue()
        ->and($result['package_manifest'])->toBe(RuntimeRolePackageManifest::class);

    foreach (['config_cache', 'packages_cache', 'services_cache', 'routes_cache', 'events_cache'] as $cache) {
        expect($result[$cache])->toContain('/capell-runtime/public/');
    }
});

/** @return array<string, mixed> */
function bootRuntimeRoleFixture(string $role, ?string $manifestState = null): array
{
    $repositoryPath = dirname(__DIR__, 5);
    $process = new Process([
        PHP_BINARY,
        $repositoryPath . '/tests/fixtures/RuntimeRole/boot-runtime-role.php',
        $role,
        ...($manifestState === null ? [] : [$manifestState]),
    ], $repositoryPath, [
        // The direct fixture must not inherit cache paths from the parent Pest process.
        'APP_CONFIG_CACHE' => false,
        'APP_PACKAGES_CACHE' => false,
        'APP_SERVICES_CACHE' => false,
        'APP_ROUTES_CACHE' => false,
        'APP_EVENTS_CACHE' => false,
        'CAPELL_RUNTIME_CACHE_STAGING' => false,
    ]);
    $process->mustRun();

    $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($result)->toBeArray();

    return $result;
}

/** @return array<string, mixed> */
function bootRuntimeRoleTestbenchFixture(string $role): array
{
    $repositoryPath = dirname(__DIR__, 5);
    $bootstrapPath = $repositoryPath . '/tests/Support/runtime-role-testbench-bootstrap.php';
    $provider = RuntimeRoleOrderingProvider::class;
    $process = new Process([
        PHP_BINARY,
        '-r',
        sprintf(
            <<<'PHP'
            require %s;

            $basePath = \Capell\Tests\Support\IsolatedTestbenchSkeleton::basePath();
            $providersPath = $basePath . '/bootstrap/providers.php';
            $appProviderPath = $basePath . '/app/Providers/RuntimeRoleAppProvider.php';
            $appProviderDirectory = dirname($appProviderPath);
            is_dir($appProviderDirectory) || mkdir($appProviderDirectory, 0777, true);
            file_put_contents($appProviderPath, <<<'APP_PROVIDER'
            <?php

            namespace App\Providers;

            use Illuminate\Support\ServiceProvider;

            final class RuntimeRoleAppProvider extends ServiceProvider
            {
            }
            APP_PROVIDER
            );
            $providers = require $providersPath;
            $providers[] = %s;
            $providers[] = 'App\\Providers\\RuntimeRoleAppProvider';
            file_put_contents($providersPath, '<?php return ' . var_export(array_values(array_unique($providers)), true) . ';');

            $application = require %s;
            $paths = $application->make(\Capell\Core\Support\Runtime\RuntimeRoleCachePaths::class);
            $role = $application->make(\Capell\Core\Support\Runtime\RuntimeRoleResolver::class)->role();

            echo json_encode([
                'role' => $role->value,
                'config_cache' => $application->getCachedConfigPath(),
                'packages_cache' => $application->getCachedPackagesPath(),
                'services_cache' => $application->getCachedServicesPath(),
                'routes_cache' => $application->getCachedRoutesPath(),
                'events_cache' => $application->getCachedEventsPath(),
                'package_manifest' => $application->make(\Illuminate\Foundation\PackageManifest::class)::class,
                'ordering_registered' => $application->bound('runtime-role.fixture.ordering'),
                'app_provider_registered' => $application->getProvider('App\\Providers\\RuntimeRoleAppProvider') !== null,
                'expected_config_cache' => $paths->config($role),
            ], JSON_THROW_ON_ERROR);
            PHP,
            var_export($repositoryPath . '/vendor/autoload.php', true),
            var_export($provider, true),
            var_export($bootstrapPath, true),
        ),
    ], $repositoryPath, [
        'CAPELL_RUNTIME_ROLE' => $role,
        'UNIQUE_TEST_TOKEN' => 'runtime-role-testbench-' . bin2hex(random_bytes(6)),
        'APP_CONFIG_CACHE' => false,
        'APP_PACKAGES_CACHE' => false,
        'APP_SERVICES_CACHE' => false,
        'APP_ROUTES_CACHE' => false,
        'APP_EVENTS_CACHE' => false,
        'CAPELL_RUNTIME_CACHE_STAGING' => false,
    ]);
    $process->mustRun();

    $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($result)->toBeArray()
        ->and($result['config_cache'])->toBe($result['expected_config_cache'])
        ->and($result['app_provider_registered'])->toBeTrue();

    return $result;
}
