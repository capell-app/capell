<?php

declare(strict_types=1);

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\TableName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const EMBEDDED_INSTALL_TABLES_MIGRATION = __DIR__ . '/../../database/migrations/2026_12_16_000010_add_embedded_install_tables_and_user_columns.php';

/** Points the default connection at an empty SQLite database holding only a host users table with one account. */
function useEmbeddedProofHost(): string
{
    $previous = (string) config('database.default');
    config(['database.connections.embedded_proof' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
    config(['database.default' => 'embedded_proof']);
    DB::purge('embedded_proof');
    DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, name VARCHAR NOT NULL, email VARCHAR NOT NULL, password VARCHAR NOT NULL)');
    DB::table('users')->insert(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.test', 'password' => 'host-hash']);

    return $previous;
}

it('creates the role restrictions table and user columns for an embedded install without foreign keys or row changes', function (): void {
    config(['capell.install.mode' => InstallMode::Embedded->value]);
    $previous = useEmbeddedProofHost();

    try {
        $migration = require EMBEDDED_INSTALL_TABLES_MIGRATION;
        $migration->up();
        $migration->up();

        $restrictions = TableName::resolve('page_role_restrictions');
        expect(Schema::hasTable($restrictions))->toBeTrue()
            ->and(Schema::getForeignKeys($restrictions))->toBe([])
            ->and(Schema::getForeignKeys('users'))->toBe([])
            ->and(Schema::hasColumns('users', ['preferred_admin_language_id', 'first_signed_in_at', 'must_change_password']))->toBeTrue()
            ->and((array) DB::table('users')->first())->toMatchArray([
                'name' => 'Ada', 'password' => 'host-hash', 'first_signed_in_at' => null, 'preferred_admin_language_id' => null,
            ]);
    } finally {
        config(['database.default' => $previous]);
        DB::purge('embedded_proof');
    }

    expect(CapellCore::getMigrations())
        ->toContain('2026_12_16_000010_add_embedded_install_tables_and_user_columns')
        ->not->toContain('2026_05_10_190832_20_create_page_role_restrictions_table')
        ->not->toContain('2026_05_10_190832_22_add_preferred_admin_language_to_users_table')
        ->not->toContain('2026_12_02_000010_add_first_sign_in_columns_to_users_table');
});

it('changes nothing in a standalone install, which has the table and columns from the original migrations', function (): void {
    config(['capell.install.mode' => InstallMode::Standalone->value]);
    $previous = useEmbeddedProofHost();

    try {
        $migration = require EMBEDDED_INSTALL_TABLES_MIGRATION;
        $migration->up();

        expect(Schema::hasTable(TableName::resolve('page_role_restrictions')))->toBeFalse()
            ->and(Schema::getColumnListing('users'))->toBe(['id', 'name', 'email', 'password']);
    } finally {
        config(['database.default' => $previous]);
        DB::purge('embedded_proof');
    }

    expect(CapellCore::getMigrations())
        ->toContain('2026_05_10_190832_20_create_page_role_restrictions_table')
        ->toContain('2026_12_02_000010_add_first_sign_in_columns_to_users_table');
});
