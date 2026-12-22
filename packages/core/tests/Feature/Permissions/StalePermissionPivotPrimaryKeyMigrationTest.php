<?php

declare(strict_types=1);

use Capell\Core\Exceptions\ForeignTableException;
use Capell\Core\Support\TableName;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The same repair on whichever database the standard suite uses, SQLite included. The foreign key
 * behaviour that only MySQL and MariaDB have is proved in tests/MariaDB/StalePermissionPivotPrimaryKeyTest.php.
 */
beforeEach(function (): void {
    config([
        'permission.table_names' => [
            'roles' => 'cap_sp_roles',
            'model_has_roles' => 'cap_sp_mhr',
            'model_has_permissions' => 'cap_sp_mhp',
        ],
        'permission.column_names' => [
            'team_foreign_key' => 'team_id',
            'model_morph_key' => 'model_id',
            'role_pivot_key' => 'role_id',
            'permission_pivot_key' => 'permission_id',
        ],
    ]);

    foreach (['cap_sp_mhr' => 'role_id', 'cap_sp_mhp' => 'permission_id'] as $name => $pivot) {
        Schema::create($name, static function (Blueprint $table) use ($name, $pivot): void {
            $table->unsignedBigInteger($pivot);
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->primary([$pivot, 'model_id', 'model_type']);
            // On SQLite the uniqueness migration adds the per-site key only where it replaces this one.
            $table->unique(['team_id', $pivot, 'model_id', 'model_type'], $name . '_team_' . substr($pivot, 0, -3) . '_model_type_unique');
        });
    }
});

afterEach(function (): void {
    Schema::dropIfExists('cap_sp_mhp');
    Schema::dropIfExists('cap_sp_mhr');
});

it('drops the stale key, keeps the rows and the per-site key, and runs twice', function (string $table, string $pivot): void {
    (require dirname(__DIR__, 3) . '/database/migrations/2026_07_23_000002_enforce_global_permission_team_uniqueness.php')->up();

    $row = [$pivot => 1, 'model_type' => 'User', 'model_id' => 5];
    DB::table($table)->insert([...$row, 'team_id' => null]);

    expect(Schema::hasIndex($table, [$pivot, 'model_id', 'model_type'], 'primary'))->toBeTrue();

    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_21_000010_drop_stale_permission_pivot_primary_keys.php';
    $migration->up();

    $indexes = Schema::getIndexes($table);
    $columns = Schema::getColumns($table);

    $migration->up();

    expect(Schema::getIndexes($table))->toBe($indexes)
        ->and(Schema::getColumns($table))->toBe($columns)
        ->and(Schema::hasIndex($table, [$pivot, 'model_id', 'model_type'], 'primary'))->toBeFalse()
        ->and(Schema::hasIndex($table, ['capell_team_scope_key', $pivot, 'model_id', 'model_type'], 'unique'))->toBeTrue()
        ->and(DB::table($table)->count())->toBe(1);

    DB::table($table)->insert([...$row, 'team_id' => 7]);

    capellExpectIntegrityViolation(fn (): bool => DB::table($table)->insert([...$row, 'team_id' => null]));
    capellExpectIntegrityViolation(fn (): bool => DB::table($table)->insert([...$row, 'team_id' => 7]));

    expect(DB::table($table)->count())->toBe(2);
})->with([
    'roles' => ['cap_sp_mhr', 'role_id'],
    'permissions' => ['cap_sp_mhp', 'permission_id'],
]);

it('leaves the stale key where the per-site key is missing, and runs twice', function (string $table, string $pivot): void {
    $indexes = Schema::getIndexes($table);
    $columns = Schema::getColumns($table);
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_21_000010_drop_stale_permission_pivot_primary_keys.php';

    $migration->up();
    $migration->up();

    expect(Schema::getIndexes($table))->toBe($indexes)
        ->and(Schema::getColumns($table))->toBe($columns)
        ->and(Schema::hasIndex($table, [$pivot, 'model_id', 'model_type'], 'primary'))->toBeTrue();
})->with([
    'roles' => ['cap_sp_mhr', 'role_id'],
    'permissions' => ['cap_sp_mhp', 'permission_id'],
]);

it('runs where the published permission tables migration no longer matches its record', function (bool $stale, string $table, string $pivot): void {
    (require dirname(__DIR__, 3) . '/database/migrations/2026_07_23_000002_enforce_global_permission_team_uniqueness.php')->up();

    if (! $stale) {
        Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->dropPrimary());
    }

    $indexes = Schema::getIndexes($table);

    $recorded = DB::table('migrations')->where('migration', 'like', '%create_permission_tables')->get();
    DB::table('migrations')->whereIn('id', $recorded->pluck('id'))->delete();

    try {
        expect(fn (): bool => TableName::externalExistsAndIsOwned($table, 'create_permission_tables'))->toThrow(ForeignTableException::class);

        (require dirname(__DIR__, 3) . '/database/migrations/2026_12_21_000010_drop_stale_permission_pivot_primary_keys.php')->up();
    } finally {
        DB::table('migrations')->insert($recorded->map(static fn (object $row): array => (array) $row)->all());
    }

    expect(Schema::hasIndex($table, [$pivot, 'model_id', 'model_type'], 'primary'))->toBeFalse()
        ->and(Schema::hasIndex($table, ['capell_team_scope_key', $pivot, 'model_id', 'model_type'], 'unique'))->toBeTrue();

    if (! $stale) {
        expect(Schema::getIndexes($table))->toBe($indexes);
    }
})->with([
    'the old key is already gone' => [false],
    'the old key is still there' => [true],
])->with([
    'roles' => ['cap_sp_mhr', 'role_id'],
    'permissions' => ['cap_sp_mhp', 'permission_id'],
]);
