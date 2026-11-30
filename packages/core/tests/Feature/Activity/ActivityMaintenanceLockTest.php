<?php

declare(strict_types=1);

use Capell\Core\Actions\Metrics\PruneMetricDailyRollupsAction;
use Capell\Core\Enums\ActivityBucketSubjectEnum;
use Capell\Core\Enums\Health\HealthStatus;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\Site;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Capell\Core\Support\Activity\ActivityMaintenanceUpgrade;
use Capell\Core\Support\Health\ActivityMaintenanceLockHealthCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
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

it('takes the lock on the server the work writes to, never on a read replica', function (): void {
    $default = DB::connection();

    if (! in_array($default->getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('A named lock is taken on MySQL and MariaDB.');
    }

    // A connection whose settings still name a read replica, as one built outside the database
    // manager keeps them. A lock taken on the replica would keep nothing apart; nothing listens
    // on its port, so reaching it fails the run.
    $split = new MySqlConnection(static fn (): PDO => $default->getPdo(), (string) $default->getDatabaseName(), '', [
        ...$default->getConfig(),
        'read' => ['host' => '127.0.0.1', 'port' => 1],
        'write' => ['host' => $default->getConfig('host'), 'port' => $default->getConfig('port')],
    ]);

    expect(new ActivityMaintenanceLock(0, $split)->run(static fn (): string => 'ran'))->toBe('ran');
});

it('refuses to take the lock where two runs could each hold one', function (Connection $connection): void {
    expect(static fn (): mixed => new ActivityMaintenanceLock(0, $connection)->run(static fn (): string => 'ran'))
        ->toThrow(RuntimeException::class, 'Nothing was changed');
})->with([
    'several write servers' => fn (): Connection => new MySqlConnection(static fn (): never => throw new LogicException('Not connected.'), 'capell', '', [
        'driver' => 'mysql',
        'database' => 'capell',
        'write' => [['host' => '10.0.0.1'], ['host' => '10.0.0.2']],
    ]),
    'several hosts' => fn (): Connection => new MySqlConnection(static fn (): never => throw new LogicException('Not connected.'), 'capell', '', [
        'driver' => 'mysql',
        'database' => 'capell',
        'host' => ['10.0.0.1', '10.0.0.2'],
    ]),
    'a transaction pooler with no direct endpoint' => fn (): Connection => new PostgresConnection(static fn (): never => throw new LogicException('Not connected.'), 'capell', '', [
        'driver' => 'pgsql',
        'database' => 'capell',
        'host' => '10.0.0.1',
        'pooled' => true,
    ]),
]);

it("stops a prune before it removes anything once the lock connection has closed, keeping the work's own error", function (): void {
    $connection = DB::connection();

    if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('A named lock is held by a connection on MySQL and MariaDB.');
    }

    CarbonImmutable::setTestNow('2026-11-30 01:00:00 UTC');
    resolve(ActivityMaintenanceUpgrade::class)->record([], []);
    $expired = ActivitySubjectDay::query()->create([
        'site_id' => Site::factory()->createOne()->getKey(),
        'language' => 'en',
        'day' => PruneMetricDailyRollupsAction::cutoff()->subDay()->toDateString(),
        'subject_type' => ActivityBucketSubjectEnum::PageView,
        'subject_key' => '42',
        'count' => 3,
    ]);
    $name = ActivityMaintenanceLock::NAME . ':' . substr(hash('sha256', (string) $connection->getDatabaseName()), 0, 16);

    try {
        new ActivityMaintenanceLock(0, $connection)->run(static function () use ($connection, $name): int {
            // The server closes the lock's connection, as a restart or a timeout would.
            $connection->statement(sprintf('KILL %d', (int) data_get($connection->selectOne('SELECT IS_USED_LOCK(?) AS holder', [$name]), 'holder')));

            return resolve(PruneMetricDailyRollupsAction::class)->execute();
        });
        $thrown = null;
    } catch (RuntimeException $runtimeException) {
        $thrown = $runtimeException;
    }

    expect($thrown?->getMessage())->toContain('lock was lost')
        ->and($thrown?->getPrevious()?->getMessage())->toContain('stopped before removing anything more')
        ->and(ActivitySubjectDay::query()->whereKey($expired->getKey())->exists())->toBeTrue();
});

it('keeps the lock file beside the database a relative path names, wherever the command runs from', function (): void {
    $file = 'capell-activity-lock-' . bin2hex(random_bytes(6)) . '.sqlite';
    touch(base_path($file));
    config()->set('database.connections.activity_lock_relative', ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false]);
    $directory = sys_get_temp_dir() . '/capell-activity-cwd-' . bin2hex(random_bytes(6));
    mkdir($directory);
    $cwd = (string) getcwd();
    chdir($directory);

    try {
        $besideDatabase = new ActivityMaintenanceLock(0, DB::connection('activity_lock_relative'))
            ->run(static fn (): bool => file_exists(base_path($file . '.activity-maintenance.lock')));

        expect($besideDatabase)->toBeTrue()
            ->and(glob($directory . '/*') ?: [])->toBe([]);
    } finally {
        chdir($cwd);
        DB::purge('activity_lock_relative');

        foreach ([...(glob(base_path($file) . '*') ?: []), ...(glob($directory . '/*') ?: [])] as $created) {
            unlink($created);
        }

        rmdir($directory);
    }
});

it("reports a lock held for longer than a night's work takes", function (): void {
    [$connection, , $databaseFile] = sharedActivityConnection();
    $lock = new ActivityMaintenanceLock(0, $connection);
    // A night's work stands in as one second, as the database keeps its own clock.
    $check = new ActivityMaintenanceLockHealthCheck($lock, maximumHeldSeconds: 1);

    try {
        expect($check->run()->status)->toBe(HealthStatus::Healthy);

        $whileHeld = $lock->run(static function () use ($check): array {
            $fresh = $check->run()->status;
            // A ceiling for a clock that never moves, not a measure of speed.
            $until = hrtime(true) + 10_000_000_000;

            do {
                Sleep::usleep(250_000);
                $later = $check->run();
            } while ($later->status === HealthStatus::Healthy && hrtime(true) < $until);

            return [$fresh, $later];
        });

        expect($whileHeld[0])->toBe(HealthStatus::Healthy)
            ->and($whileHeld[1]->status)->toBe(HealthStatus::Warning)
            ->and($whileHeld[1]->metrics['heldSeconds'])->toBeGreaterThan(1)
            ->and($check->run()->status)->toBe(HealthStatus::Healthy);
    } finally {

        if ($databaseFile !== null) {
            foreach (glob($databaseFile . '*') ?: [] as $file) {
                unlink($file);
            }
        }
    }
});
