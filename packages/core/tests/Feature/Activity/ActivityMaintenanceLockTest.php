<?php

declare(strict_types=1);

use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Process;

/**
 * The connection the activity is stored on, as another process reaches it. An in-memory test
 * database is private to this process, so a database file stands in for it.
 *
 * @return array{0: ConnectionInterface, 1: array<string, mixed>, 2: ?string}
 */
function sharedActivityConnection(): array
{
    $default = DB::connection();

    if ($default->getDriverName() !== 'sqlite') {
        return [$default, $default->getConfig(), null];
    }

    $file = tempnam(sys_get_temp_dir(), 'capell-activity-lock-');
    $config = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false];
    config()->set('database.connections.activity_lock_file', $config);

    return [DB::connection('activity_lock_file'), $config, $file];
}

it('refuses a prune while another process holds the lock on the same database, whatever cache store each uses', function (): void {
    [$connection, $config, $databaseFile] = sharedActivityConnection();
    $directory = sys_get_temp_dir() . '/capell-activity-lock-' . bin2hex(random_bytes(6));
    mkdir($directory);
    file_put_contents($directory . '/connection.json', json_encode($config, JSON_THROW_ON_ERROR));
    $holder = new Process([
        PHP_BINARY,
        dirname(__DIR__, 2) . '/fixtures/activity-maintenance-lock-holder.php',
        dirname(__DIR__, 5),
        $directory . '/connection.json',
        $directory . '/ready',
        $directory . '/release',
    ]);
    $holder->start();

    try {
        // A ceiling for a holder that never starts, not a measure of how fast it starts.
        $until = hrtime(true) + 30_000_000_000;

        while (! file_exists($directory . '/ready') && $holder->isRunning() && hrtime(true) < $until) {
            Sleep::usleep(20_000);
        }

        expect(file_exists($directory . '/ready'))->toBeTrue($holder->getErrorOutput());

        app()->instance(ActivityMaintenanceLock::class, new ActivityMaintenanceLock(0, $connection));

        artisanCommand('capell:activity:prune')
            ->expectsOutputToContain('Another activity rollup or prune is still running')
            ->assertFailed();

        touch($directory . '/release');
        $holder->wait();

        // Once the other process has let go, the work runs.
        expect(new ActivityMaintenanceLock(0, $connection)->run(static fn (): string => 'ran'))->toBe('ran');
    } finally {
        touch($directory . '/release');
        $holder->stop(5);

        foreach (glob($directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($directory);

        if ($databaseFile !== null) {
            foreach (glob($databaseFile . '*') ?: [] as $file) {
                unlink($file);
            }
        }
    }
});
