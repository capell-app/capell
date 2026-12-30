<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

afterEach(function (): void {
    foreach (['own_person_permissions', 'own-person-roles', 'own_role_permissions'] as $table) {
        Schema::dropIfExists($table);
    }
});

it('indexes the links of permission tables under the names a site gave them, once, and takes only its own index back', function (): void {
    config([
        'permission.table_names.model_has_permissions' => 'own_person_permissions',
        'permission.table_names.model_has_roles' => 'own-person-roles',
        'permission.table_names.role_has_permissions' => 'own_role_permissions',
        'permission.column_names.role_pivot_key' => 'own_role_id',
        'permission.column_names.permission_pivot_key' => 'own_permission_id',
    ]);
    Schema::create('own_person_permissions', static fn (Blueprint $table) => $table->unsignedBigInteger('own_permission_id'));
    Schema::create('own-person-roles', static fn (Blueprint $table) => $table->unsignedBigInteger('own_role_id'));
    // This one has an index already, as MySQL and MariaDB make for every link.
    Schema::create('own_role_permissions', static fn (Blueprint $table) => $table->unsignedBigInteger('own_role_id')->index('kept_by_the_site'));

    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_30_000020_index_the_columns_the_permission_library_looks_up.php';
    $counts = static fn (): array => array_map(static fn (string $table): int => count(Schema::getIndexes($table)), ['own_person_permissions', 'own-person-roles', 'own_role_permissions']);

    $migration->up();
    $migration->up();
    expect($counts())->toBe([1, 1, 1])
        ->and(Schema::hasIndex('own_person_permissions', ['own_permission_id']))->toBeTrue()
        ->and(Schema::hasIndex('own-person-roles', ['own_role_id']))->toBeTrue()
        // A dot would be read as the schema of the index, which PostgreSQL refuses.
        ->and(preg_grep('/[.-]/', Schema::getIndexListing('own-person-roles')))->toBe([]);

    $migration->down();
    $migration->down();
    expect($counts())->toBe([0, 0, 1])->and(Schema::hasIndex('own_role_permissions', 'kept_by_the_site'))->toBeTrue();
});
