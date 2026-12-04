<?php

declare(strict_types=1);

use Capell\Core\Support\Database\RuntimeSchemaState;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterFacades;
use Illuminate\Foundation\ProviderRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ServiceProvider;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$basePath = sys_get_temp_dir() . '/capell-runtime-schema-boot-' . bin2hex(random_bytes(6));
$files = new Filesystem;
$files->ensureDirectoryExists($basePath . '/bootstrap/cache');
$values = [];

try {
    for ($boot = 1; $boot <= 2; $boot++) {
        $app = new Application($basePath);
        $app->instance('config', new Repository([
            'app' => ['aliases' => ['Cache' => Cache::class]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']]],
        ]));
        $app->bootstrapWith([RegisterFacades::class]);

        $probeProvider = new class($app) extends ServiceProvider
        {
            #[Override]
            public function register(): void
            {
                // Package providers can inspect lifecycle tables during registration.
                resolve(RuntimeSchemaState::class)->hasTable('capell_extensions');
            }
        };
        new ProviderRepository($app, $files, $app->getCachedServicesPath())->load([
            DatabaseServiceProvider::class,
            $probeProvider::class,
            CacheServiceProvider::class,
        ]);
        $app->boot();

        // Ordinary application code loads Laravel's conventional facade alias.
        class_exists('Cache');
        $store = Cache::store();
        $values[] = $store->get('runtime-schema-boot');
        $store->put('runtime-schema-boot', $boot);
        $values[] = $store->get('runtime-schema-boot');
        $app->flush();
    }

    echo json_encode($values, JSON_THROW_ON_ERROR);
} finally {
    $files->deleteDirectory($basePath);
}
