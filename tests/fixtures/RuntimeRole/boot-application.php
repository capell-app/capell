<?php

declare(strict_types=1);

/*
 * Boots the application at the given path in its own process and prints its provider list.
 *
 * list           read the merged provider list without registering any provider
 * boot           boot the application
 * build          boot it, then build the role manifests
 * edit-and-build boot it, replace bootstrap/providers.php with providers.next.php, then build
 * doctor         boot it, then run the runtime role check
 */

use Capell\Core\Actions\Runtime\BuildRuntimeRoleProviderManifestsAction;
use Capell\Core\Support\Diagnostics\Checks\RuntimeRoleCheck;
use Capell\Core\Support\Runtime\RuntimeRoleBootstrap;
use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Bootstrap\RegisterFacades;
use Illuminate\Foundation\Bootstrap\RegisterProviders;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

[, $basePath, $action] = $argv;

foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    $loader->addPsr4('App\\', $basePath . '/app');
}

$mergeOnly = new class extends RegisterProviders
{
    #[Override]
    public function bootstrap(ApplicationContract $app): void
    {
        $this->mergeAdditionalProviders($app);
    }
};

$application = new Application($basePath);
$application->instance($mergeOnly::class, $mergeOnly);
RuntimeRoleBootstrap::configure($application);
$application->bootstrapWith([
    LoadEnvironmentVariables::class,
    LoadConfiguration::class,
    RegisterFacades::class,
    ...($action === 'list' ? [$mergeOnly::class] : [RegisterProviders::class, BootProviders::class]),
]);

if ($action === 'edit-and-build') {
    copy($basePath . '/bootstrap/providers.next.php', $basePath . '/bootstrap/providers.php');
}

if (in_array($action, ['build', 'edit-and-build'], true)) {
    $application->make(BuildRuntimeRoleProviderManifestsAction::class)->handle();
}

$configuration = $application->make(Repository::class)->all();
$check = $action === 'doctor' ? $application->make(RuntimeRoleCheck::class)->check() : null;

echo json_encode([
    'providers' => array_values(array_filter(
        $configuration['app']['providers'],
        static fn (string $provider): bool => str_starts_with($provider, 'App\\'),
    )),
    'configuration' => $configuration,
    'doctor' => $check?->toArray(),
], JSON_THROW_ON_ERROR);
