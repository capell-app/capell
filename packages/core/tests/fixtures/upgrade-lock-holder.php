<?php

declare(strict_types=1);

use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Database\Platforms\MariaDbDatabasePlatform;
use Capell\Core\Support\Database\Platforms\MySqlDatabasePlatform;
use Capell\Core\Support\Database\Platforms\PostgresDatabasePlatform;
use Capell\Core\Support\Database\Platforms\SqliteDatabasePlatform;
use Capell\Core\Support\Upgrade\DatabaseUpgradeLock;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Sleep;

// Another upgrade on the same site, in a process of its own, so that a test can kill it. It writes down whether it got
// the lock and then works until it is stopped, or for a minute, so a test that failed leaves nothing behind.
$arguments = is_array($argv ?? null) ? array_map(strval(...), $argv) : [];

require ($arguments[1] ?? '') . '/vendor/autoload.php';

throw_if(count($arguments) !== 6, InvalidArgumentException::class, 'Expected workspace, connection file, storage path, answer path and what to do.');

[, $workspace, $connectionPath, $storagePath, $answerPath, $work] = $arguments;

$app = new Application($workspace);
$app->useStoragePath($storagePath);
$app->instance('config', new Repository(['database' => [
    'default' => 'upgrade_lock',
    'connections' => ['upgrade_lock' => json_decode((string) file_get_contents($connectionPath), true, flags: JSON_THROW_ON_ERROR)],
]]));
Facade::setFacadeApplication($app);
$app->register(EventServiceProvider::class);
$app->register(FilesystemServiceProvider::class);
$app->register(DatabaseServiceProvider::class);
$app->instance(DatabasePlatformRegistry::class, new DatabasePlatformRegistry(
    [new MySqlDatabasePlatform, new MariaDbDatabasePlatform, new SqliteDatabasePlatform, new PostgresDatabasePlatform],
    $app->make(DatabaseManager::class),
));

$token = new DatabaseUpgradeLock()->acquire('capell:upgrade', 1500);
$child = $token !== null && $work === 'with-child'
    ? proc_open([PHP_BINARY, '-n', '-r', 'usleep(60000000);'], [], $pipes)
    : null;

file_put_contents($answerPath . '.part', json_encode([
    'token' => $token,
    'child' => is_resource($child) ? proc_get_status($child)['pid'] : null,
], JSON_THROW_ON_ERROR));
rename($answerPath . '.part', $answerPath);

if ($token !== null && str_starts_with($work, 'sql:')) {
    DB::unprepared(substr($work, 4));
}

Sleep::sleep($token === null ? 0 : 60);
