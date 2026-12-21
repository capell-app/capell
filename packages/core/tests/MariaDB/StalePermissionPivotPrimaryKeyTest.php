<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Installs that recorded the early team id permission migration kept the legacy
 * (pivot, model_id, model_type) primary key beside the per-site unique key, which refuses the same
 * role or permission on one model account-wide and on a site. The key backs the pivot foreign key
 * there, so only a real MySQL or MariaDB server shows the fault. Declared in phpunit.mariadb.xml.
 */
it('drops the stale pivot primary key so an assignment can be held account-wide and on a site', function (string $pivotTable, string $pivot, string $definitions): void {
    $connectionName = getenv('CAPELL_MARIADB_CONNECTION');
    throw_unless(is_string($connectionName) && $connectionName !== '', RuntimeException::class, 'Set CAPELL_MARIADB_CONNECTION to a disposable MariaDB connection before running phpunit.mariadb.xml.');

    /** @var array{driver: string, host: string, port: int|string, username: string, password: string}|null $server */
    $server = config('database.connections.' . $connectionName);
    throw_unless(is_array($server) && in_array($server['driver'], ['mysql', 'mariadb'], true), RuntimeException::class, 'The named MariaDB connection must use the mysql or mariadb driver.');

    $pdo = new PDO(sprintf('mysql:host=%s;port=%s', $server['host'], $server['port']), $server['username'], $server['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $database = 'capell_stale_pivot_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
    $pdo->exec('CREATE DATABASE `' . $database . '`');
    $previous = DB::getDefaultConnection();

    try {
        config(['database.connections.stale_pivot_proof' => [
            ...$server,
            'driver' => 'mysql',
            'database' => $database,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ]]);
        config(['permission.table_names' => [
            'roles' => 'roles',
            'permissions' => 'permissions',
            'model_has_roles' => 'model_has_roles',
            'model_has_permissions' => 'model_has_permissions',
            'role_has_permissions' => 'role_has_permissions',
        ]]);
        $connection = DB::connection('stale_pivot_proof');
        DB::setDefaultConnection('stale_pivot_proof');

        // The production shape: the legacy primary key is the only index behind the pivot foreign key.
        $connection->statement('CREATE TABLE migrations (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(255) NOT NULL, batch INT NOT NULL)');
        $connection->table('migrations')->insert([
            ['migration' => '2025_07_20_161852_create_permission_tables', 'batch' => 1],
        ]);
        $connection->statement('CREATE TABLE ' . $definitions . ' (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255) NOT NULL)');
        $connection->statement(sprintf(
            'CREATE TABLE %1$s (`%2$s` BIGINT UNSIGNED NOT NULL, model_type VARCHAR(255) NOT NULL, model_id BIGINT UNSIGNED NOT NULL, team_id BIGINT UNSIGNED NULL,'
            . ' capell_team_scope_key BIGINT UNSIGNED AS (COALESCE(team_id, 0)) STORED,'
            . ' PRIMARY KEY (`%2$s`, model_id, model_type),'
            . ' UNIQUE KEY %1$s_capell_global_team_unique (capell_team_scope_key, `%2$s`, model_id, model_type),'
            . ' CONSTRAINT %1$s_%2$s_foreign FOREIGN KEY (`%2$s`) REFERENCES %3$s (id) ON DELETE CASCADE)',
            $pivotTable,
            $pivot,
            $definitions,
        ));
        $definitionId = (int) $connection->table($definitions)->insertGetId(['name' => 'probe']);
        $assign = static fn (?int $team) => $connection->table($pivotTable)->insert([
            $pivot => $definitionId,
            'model_type' => 'User',
            'model_id' => 900036,
            'team_id' => $team,
        ]);

        $assign(null);
        expect(fn () => $assign(1))->toThrow(UniqueConstraintViolationException::class, 'PRIMARY');

        $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_21_000010_drop_stale_permission_pivot_primary_keys.php';
        $migration->up();
        $migration->up();

        $assign(1);

        expect($connection->table($pivotTable)->count())->toBe(2)
            ->and(Schema::hasIndex($pivotTable, [$pivot, 'model_id', 'model_type'], 'primary'))->toBeFalse()
            ->and(Schema::getForeignKeys($pivotTable))->toHaveCount(1)
            ->and(fn () => $assign(1))->toThrow(UniqueConstraintViolationException::class, $pivotTable . '_capell_global_team_unique');
    } finally {
        DB::setDefaultConnection($previous);
        DB::purge('stale_pivot_proof');
        $pdo->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    }
})->with([
    'roles' => ['model_has_roles', 'role_id', 'roles'],
    'permissions' => ['model_has_permissions', 'permission_id', 'permissions'],
]);
