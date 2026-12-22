<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Installs that recorded the early team id permission migration kept the legacy
 * (pivot, model_id, model_type) primary key beside the per-site unique key, which refuses the same
 * role or permission on one model account-wide and on a site. The key can back the pivot foreign key
 * there, so only a real MySQL or MariaDB server shows the fault. Declared in phpunit.mariadb.xml.
 *
 * Every table here comes from the permission package's own migration and Core's own later ones, so
 * the shapes are the ones installs have.
 */
const STANDARD_PERMISSION_NAMES = [
    'permission.table_names' => [
        'roles' => 'roles',
        'permissions' => 'permissions',
        'model_has_roles' => 'model_has_roles',
        'model_has_permissions' => 'model_has_permissions',
        'role_has_permissions' => 'role_has_permissions',
    ],
    'permission.column_names' => [
        'role_pivot_key' => null,
        'permission_pivot_key' => null,
        'model_morph_key' => 'model_id',
        'team_foreign_key' => 'team_id',
    ],
];

const CUSTOM_PERMISSION_NAMES = [
    'permission.table_names' => [
        'roles' => 'acl_roles',
        'permissions' => 'acl_permissions',
        'model_has_roles' => 'acl_people_roles',
        'model_has_permissions' => 'acl_people_permissions',
        'role_has_permissions' => 'acl_role_permissions',
    ],
    'permission.column_names' => [
        'role_pivot_key' => 'acl_role',
        'permission_pivot_key' => 'acl_permission',
        'model_morph_key' => 'holder_id',
        'team_foreign_key' => 'site_id',
    ],
];

/**
 * @param  array<string, array<string, string|null>>  $names
 * @param  Closure(): void  $proof
 */
function onDisposablePermissionDatabase(array $names, bool $teams, Closure $proof): void
{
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
        config([
            'database.connections.stale_pivot_proof' => [
                ...$server,
                'database' => $database,
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
            ],
            'permission.teams' => $teams,
            'permission.testing' => false,
            ...$names,
        ]);
        DB::setDefaultConnection('stale_pivot_proof');

        Schema::create('migrations', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('migration');
            $table->integer('batch');
        });
        DB::table('migrations')->insert(['migration' => '2025_07_20_161852_create_permission_tables', 'batch' => 1]);
        permissionMigration(dirname(__DIR__, 4) . '/vendor/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub');

        $proof();
    } finally {
        DB::setDefaultConnection($previous);
        DB::purge('stale_pivot_proof');
        $pdo->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    }
}

function permissionMigration(string $path): void
{
    $migration = require str_contains($path, '/') ? $path : dirname(__DIR__, 2) . '/database/migrations/' . $path . '.php';
    throw_unless($migration instanceof Migration && method_exists($migration, 'up'), RuntimeException::class, $path . ' is not a migration.');
    $migration->up();
}

/** What the team id migration did in early releases: it added the column and left the primary key. */
function addTeamColumnAsEarlyReleasesDid(): void
{
    $team = config()->string('permission.column_names.team_foreign_key');

    foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $key) {
        Schema::table(config()->string('permission.table_names.' . $key), static function (Blueprint $table) use ($team): void {
            $table->unsignedBigInteger($team)->nullable();
            $table->index($team);
        });
    }
}

function permissionTableDefinition(string $table): string
{
    $row = (array) DB::selectOne('SHOW CREATE TABLE `' . $table . '`');

    return (string) $row['Create Table'];
}

/** @return list<array<string, mixed>> */
function permissionPivotRows(string $table): array
{
    $rows = array_map(static fn (object $row): array => (array) $row, DB::table($table)->get()->all());
    sort($rows);

    return $rows;
}

it('drops the stale pivot primary key and keeps every assignment', function (string $kind, array $names, bool $foreignKeyHasOwnIndex): void {
    onDisposablePermissionDatabase($names, teams: false, proof: function () use ($kind, $foreignKeyHasOwnIndex): void {
        $table = config()->string('permission.table_names.model_has_' . $kind . 's');
        $definitions = config()->string('permission.table_names.' . $kind . 's');
        // The standard config holds null here, so a default passed to config() would never apply.
        $customPivot = config('permission.column_names.' . $kind . '_pivot_key');
        $pivot = is_string($customPivot) ? $customPivot : $kind . '_id';
        $holder = config()->string('permission.column_names.model_morph_key');
        $team = config()->string('permission.column_names.team_foreign_key');
        $legacyKey = [$pivot, $holder, 'model_type'];

        addTeamColumnAsEarlyReleasesDid();
        permissionMigration('2026_07_23_000002_enforce_global_permission_team_uniqueness');

        if ($foreignKeyHasOwnIndex) {
            Schema::table($table, static function (Blueprint $blueprint) use ($pivot): void {
                $blueprint->index($pivot, 'own_pivot_index');
            });
        }

        $indexesOnPivot = static fn (): int => count(array_filter(
            Schema::getIndexes($table),
            static fn (array $index): bool => ! $index['primary'] && $index['columns'][0] === $pivot,
        ));

        // The shape this proof is about: the old key beside the per-site one.
        expect(Schema::hasIndex($table, $legacyKey, 'primary'))->toBeTrue()
            ->and(Schema::hasIndex($table, ['capell_team_scope_key', ...$legacyKey], 'unique'))->toBeTrue()
            ->and($indexesOnPivot())->toBe($foreignKeyHasOwnIndex ? 1 : 0);

        $first = DB::table($definitions)->insertGetId(['name' => 'editor', 'guard_name' => 'web']);
        $second = DB::table($definitions)->insertGetId(['name' => 'author', 'guard_name' => 'web']);
        $assign = static fn (int $definition, int $person, ?int $site): bool => DB::table($table)->insert([
            $pivot => $definition, 'model_type' => 'User', $holder => $person, $team => $site,
        ]);
        $assign($first, 1, null);
        $assign($second, 1, 7);
        $assign($first, 2, 7);
        $assign($first, 3, 8);
        $assign($second, 3, null);

        expect(fn (): bool => $assign($first, 1, 7))->toThrow(UniqueConstraintViolationException::class, 'PRIMARY');

        $before = permissionPivotRows($table);
        $foreignKeys = Schema::getForeignKeys($table);

        permissionMigration('2026_12_21_000010_drop_stale_permission_pivot_primary_keys');
        $repaired = permissionTableDefinition($table);

        expect(permissionPivotRows($table))->toHaveCount(5)->toBe($before)
            ->and(Schema::hasIndex($table, $legacyKey, 'primary'))->toBeFalse()
            ->and(Schema::getForeignKeys($table))->toBe($foreignKeys)
            ->and($foreignKeys)->toHaveCount(1)
            ->and($indexesOnPivot())->toBe(1);

        permissionMigration('2026_12_21_000010_drop_stale_permission_pivot_primary_keys');

        expect(permissionTableDefinition($table))->toBe($repaired)
            ->and(permissionPivotRows($table))->toBe($before);

        // The same assignment now fits account-wide and on a site, each of them once.
        $assign($first, 1, 7);

        expect(fn (): bool => $assign($first, 1, 7))->toThrow(UniqueConstraintViolationException::class, 'capell_global_team_unique')
            ->and(fn (): bool => $assign($first, 1, null))->toThrow(UniqueConstraintViolationException::class, 'capell_global_team_unique')
            ->and(DB::table($table)->count())->toBe(6);

        DB::table($definitions)->where('id', $first)->delete();

        expect(DB::table($table)->where($pivot, $first)->count())->toBe(0)
            ->and(DB::table($table)->count())->toBe(2);
    });
})->with([
    'roles' => ['role'],
    'permissions' => ['permission'],
])->with([
    'standard names' => [STANDARD_PERMISSION_NAMES],
    'custom table and column names' => [CUSTOM_PERMISSION_NAMES],
])->with([
    'the old key is the only index behind the foreign key' => [false],
    'the foreign key has its own index' => [true],
]);

it('changes nothing on a fresh install', function (array $names, bool $teams): void {
    onDisposablePermissionDatabase($names, $teams, function (): void {
        permissionMigration('2026_05_10_190832_19_add_team_id_to_permission_tables');
        permissionMigration('2026_07_23_000002_enforce_global_permission_team_uniqueness');

        $tables = array_values(config()->array('permission.table_names'));
        $before = array_map(permissionTableDefinition(...), $tables);

        permissionMigration('2026_12_21_000010_drop_stale_permission_pivot_primary_keys');

        expect(array_map(permissionTableDefinition(...), $tables))->toBe($before)
            ->and(Schema::getIndexes(config()->string('permission.table_names.model_has_roles')))
            ->each(fn ($index) => $index->primary->toBeFalse());
    });
})->with([
    'standard names, teams switched on first' => [STANDARD_PERMISSION_NAMES, true],
    'standard names, teams switched on by Core' => [STANDARD_PERMISSION_NAMES, false],
    'custom table and column names, teams switched on first' => [CUSTOM_PERMISSION_NAMES, true],
]);

it('leaves the old key where nothing else keeps assignments unique', function (): void {
    onDisposablePermissionDatabase(STANDARD_PERMISSION_NAMES, teams: false, proof: function (): void {
        addTeamColumnAsEarlyReleasesDid();
        $before = permissionTableDefinition('model_has_roles');

        permissionMigration('2026_12_21_000010_drop_stale_permission_pivot_primary_keys');

        expect(permissionTableDefinition('model_has_roles'))->toBe($before)
            ->and(Schema::hasIndex('model_has_roles', ['role_id', 'model_id', 'model_type'], 'primary'))->toBeTrue();
    });
});
