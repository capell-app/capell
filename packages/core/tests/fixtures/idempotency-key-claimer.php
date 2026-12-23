<?php

declare(strict_types=1);

use Capell\Core\Support\Idempotency\IdempotencyKeyStore;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Sleep;

// One of several callers that claim the same keys at the same moments, each in its own process and on its own
// connection. It prints what it was told for each key.
$arguments = is_array($argv ?? null) ? array_map(strval(...), $argv) : [];

require ($arguments[1] ?? '') . '/vendor/autoload.php';

throw_if(count($arguments) !== 5, InvalidArgumentException::class, 'Expected workspace, directory, caller number and number of keys.');

[, $workspace, $directory, $caller, $keys] = $arguments;

$app = new Application($workspace);
$app->instance('config', new Repository([]));
Facade::setFacadeApplication($app);

$capsule = new Capsule($app);
$config = (array) json_decode((string) file_get_contents($directory . '/connection.json'), true, flags: JSON_THROW_ON_ERROR);
$capsule->addConnection([...$config, 'name' => 'default']);
$capsule->setEventDispatcher(new Dispatcher($app));
$capsule->bootEloquent();

$app->instance('db', $capsule->getDatabaseManager());
$capsule->getConnection()->getPdo();

touch($directory . '/ready-' . $caller);
// A ceiling, so a parent that failed cannot leave this process behind.
$until = hrtime(true) + 60_000_000_000;

while (! file_exists($directory . '/start') && hrtime(true) < $until) {
    Sleep::usleep(1_000);
}

$start = (float) file_get_contents($directory . '/start');
$told = [];

for ($key = 0; $key < (int) $keys; $key++) {
    // Every caller waits for the same moment, or the callers would take turns and never meet.
    while (microtime(true) < $start + $key * 0.02) {
        Sleep::usleep(100);
    }

    try {
        $told[] = new IdempotencyKeyStore()->claim('order:' . $key, hash('sha256', 'order'), 600)->state->name;
    } catch (Throwable $throwable) {
        $told[] = $throwable::class . ': ' . $throwable->getMessage();
    }
}

echo json_encode($told, JSON_THROW_ON_ERROR);
