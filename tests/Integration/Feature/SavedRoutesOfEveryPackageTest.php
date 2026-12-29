<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\Manifest\ManifestValidator;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Composer\InstalledVersions;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * A site on disk with Capell and every optional package of the checkout named by CAPELL_PACKAGES_ROOT, all of them on.
 * A package that needs a library Core does not install stays out, and so does what needs that package.
 *
 * @return array{string, list<string>} Its folder, and the optional packages it has.
 */
function siteWithEveryPackage(string $optional): array
{
    $root = dirname(__DIR__, 3);
    $files = new Filesystem;
    $json = static fn (string $file): array => json_decode($files->get($file), true, flags: JSON_THROW_ON_ERROR);
    $site = sys_get_temp_dir() . '/capell-every-package-' . bin2hex(random_bytes(8));
    foreach (['bootstrap/cache', 'config', 'database', 'routes', 'app', 'lang', 'public', 'resources/views', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'] as $folder) {
        $files->ensureDirectoryExists($site . '/' . $folder);
    }

    $folders = [];
    $requires = [];
    foreach ([...array_map(static fn (string $name): string => $root . '/packages/' . $name, ['core', 'admin', 'frontend', 'marketplace']), ...($files->glob($optional . '/packages/*') ?: [])] as $folder) {
        if (is_file($folder . '/capell.json') && is_file($folder . '/composer.json')) {
            $composer = $json($folder . '/composer.json');
            $folders[$composer['name']] = $folder;
            $requires[$composer['name']] = array_filter(array_keys($composer['require'] ?? []), static fn (string $name): bool => str_contains($name, '/'));
        }
    }

    do {
        $before = count($folders);
        $folders = array_filter($folders, static fn (string $name): bool => array_all(
            $requires[$name],
            static fn (string $needed): bool => isset($folders[$needed]) || (! isset($requires[$needed]) && InstalledVersions::isInstalled($needed)),
        ), ARRAY_FILTER_USE_KEY);
    } while (count($folders) !== $before);

    $development = $json($root . '/vendor/composer/installed.json');
    $needed = array_merge(...array_values(array_intersect_key($requires, $folders)));
    $providers = [];
    foreach ($development['packages'] as $package) {
        if (! in_array($package['name'], $development['dev-package-names'], true) || in_array($package['name'], $needed, true)) {
            array_push($providers, ...$package['extra']['laravel']['providers'] ?? []);
        }
    }

    $loader = new ManifestLoader(new ManifestValidator);
    $manifests = [];
    foreach ($folders as $folder) {
        $manifest = $loader->load($folder . '/capell.json');
        $manifests[$manifest->name] = $manifest->toArray();
        array_push($providers, ...$json($folder . '/composer.json')['extra']['laravel']['providers'] ?? []);
    }

    $files->link($root . '/vendor', $site . '/vendor');
    $files->put($site . '/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]], JSON_THROW_ON_ERROR));
    $files->put($site . '/site.json', json_encode(['providers' => array_values(array_unique($providers)), 'packages' => array_keys($manifests)], JSON_THROW_ON_ERROR));
    $files->put($site . '/bootstrap/cache/capell-package-manifests.php', '<?php return ' . var_export($manifests, true) . ';');
    // An installed site reads from its database which packages are on before it registers their providers.
    $files->put($site . '/bootstrap/app.php', '<?php $app = (require ' . var_export($root . '/packages/admin/tests/Fixtures/LatePanels/application.php', true) . ')(dirname(__DIR__));'
        . ' $app->afterResolving(' . InstalledRuntimeLifecycle::class . '::class, static function (): void {'
        . ' foreach (' . var_export(array_keys($manifests), true) . ' as $package) { ' . CapellCore::class . '::forcePackageInstalled($package); } }); return $app;');
    $files->put($site . '/routes/web.php', '<?php');
    $files->put($site . '/database/database.sqlite', '');
    $files->put($site . '/artisan', '<?php ini_set("memory_limit", "-1"); require __DIR__ . "/vendor/autoload.php"; require ' . var_export($root . '/scripts/optional-packages-autoload.php', true) . ';'
        . ' $status = (require __DIR__ . "/bootstrap/app.php")->handleCommand(new Symfony\Component\Console\Input\ArgvInput);'
        // Laravel's own handler would show the failure and still end with 0.
        . ' set_exception_handler(null); $status === 0 || throw new RuntimeException("The command ended with " . $status . ".");');

    return [$site, array_values(array_filter(array_keys($folders), static fn (string $name): bool => str_starts_with($folders[$name], $optional)))];
}

/** @param  list<string>  $command */
function commandOfSiteWithEveryPackage(string $site, array $command): string
{
    // Hang ceiling only: a command takes a few seconds.
    $process = new Process([PHP_BINARY, $site . '/artisan', ...$command], $site, [
        'APP_ENV' => 'local',
        'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
        'APP_URL' => 'https://site.example.test',
        'CACHE_STORE' => 'array',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $site . '/database/database.sqlite',
        'LOG_CHANNEL' => 'single',
    ], timeout: 300);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput() . $process->getOutput());

    return $process->getOutput();
}

/** @return list<string> What each route answers and its name, unless Laravel made the name up. */
function routesOfSiteWithEveryPackage(string $site): array
{
    $routes = array_map(
        static fn (array $route): string => $route['method'] . ' ' . $route['domain'] . '/' . $route['uri'] . ' ' . (str_starts_with((string) $route['name'], 'generated::') ? '' : $route['name']),
        json_decode(commandOfSiteWithEveryPackage($site, ['route:list', '--json']), true, flags: JSON_THROW_ON_ERROR),
    );
    sort($routes);

    return $routes;
}

// Bug caught: beside one of the optional packages, `route:cache` left out Pages, Media, Users, Settings and more.
it('answers the same addresses with cached routes as without, with every optional package', function (): void {
    $optional = getenv('CAPELL_PACKAGES_ROOT');
    if (! is_string($optional) || $optional === '') {
        $this->markTestSkipped('Requires CAPELL_PACKAGES_ROOT, a checkout of the optional packages.');
    }

    [$site, $packages] = siteWithEveryPackage((string) realpath($optional));

    try {
        $without = routesOfSiteWithEveryPackage($site);
        commandOfSiteWithEveryPackage($site, ['route:cache']);

        // The package that brought the bug about has to be among them, or this proves little.
        expect($packages)->toContain('capell-app/extension-cookbook')
            ->and(implode("\n", $without))->toContain('filament.admin.resources.pages.create')
            ->and(routesOfSiteWithEveryPackage($site))->toBe($without);
    } finally {
        new Filesystem()->deleteDirectory($site);
    }
});
