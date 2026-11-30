<?php

declare(strict_types=1);

use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Database\Platforms\MariaDbDatabasePlatform;
use Capell\Core\Support\Database\Platforms\MySqlDatabasePlatform;
use Capell\Core\Support\Database\Platforms\PostgresDatabasePlatform;
use Capell\Core\Support\Database\Platforms\SqliteDatabasePlatform;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Sleep;

// A second console or server: it holds the activity maintenance lock on the same database until
// it is told to let go. Its cache is its own, as a console's is when the cache store is not
// shared, so only a lock held in the database can stop the other process.
$arguments = is_array($argv ?? null) ? array_map(strval(...), $argv) : [];

require ($arguments[1] ?? '') . '/vendor/autoload.php';

throw_if(count($arguments) !== 5, InvalidArgumentException::class, 'Expected workspace, connection file, ready and release paths.');

[, $workspace, $connectionPath, $readyPath, $releasePath] = $arguments;

$app = new Application($workspace);
$app->instance('config', new Repository(['cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]]]));
$app->register(CacheServiceProvider::class);
Facade::setFacadeApplication($app);

$capsule = new Capsule;
$capsule->addConnection(json_decode((string) file_get_contents($connectionPath), true, flags: JSON_THROW_ON_ERROR), 'activity');

// No Capell application boots here, so the database platforms are given rather than resolved.
$platforms = new DatabasePlatformRegistry([new MySqlDatabasePlatform, new MariaDbDatabasePlatform, new SqliteDatabasePlatform, new PostgresDatabasePlatform]);

new ActivityMaintenanceLock(0, $capsule->getConnection('activity'), $platforms)->run(static function () use ($readyPath, $releasePath): void {
    touch($readyPath);
    // A ceiling, so a parent that failed cannot leave this process behind.
    $until = hrtime(true) + 60_000_000_000;

    while (! file_exists($releasePath) && hrtime(true) < $until) {
        Sleep::usleep(20_000);
    }
});
