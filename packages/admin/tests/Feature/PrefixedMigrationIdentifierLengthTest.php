<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->migrationDirectoryPreviousPath = database_path();
    $this->migrationDirectoryRoot = sys_get_temp_dir() . '/capell-prefixed-identifiers-' . bin2hex(random_bytes(8));
    mkdir($this->migrationDirectoryRoot . '/migrations', 0755, true);
    app()->useDatabasePath($this->migrationDirectoryRoot);
});

afterEach(function (): void {
    app()->useDatabasePath($this->migrationDirectoryPreviousPath);
    (new Filesystem)->deleteDirectory($this->migrationDirectoryRoot);
});

// MariaDB and MySQL refuse an index or key name over 64 characters (error 1059) and PostgreSQL
// truncates past 63, so a derived name that fits unprefixed can stop a prefixed install outright.
it('keeps every core, admin and marketplace index and foreign-key name within the identifier cap under a table prefix', function (): void {
    $previous = DB::getDefaultConnection();
    config()->set('database.connections.prefixed_identifiers', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]);
    config()->set('capell.database', ['table_prefix' => 'capell_']);
    DB::setDefaultConnection('prefixed_identifiers');

    try {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email');
        });
        $vendor = dirname(__DIR__, 4) . '/vendor';
        (require $vendor . '/spatie/laravel-settings/database/migrations/create_settings_table.php.stub')->up();
        (require $vendor . '/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub')->up();
        $repository = resolve('migrator')->getRepository();
        $repository->createRepository();
        copy($vendor . '/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub', database_path('migrations/2026_05_10_190824_create_permission_tables.php'));
        $repository->log('2026_05_10_190824_create_permission_tables', 1);

        $exit = Artisan::call('migrate', [
            '--path' => array_map(static fn (string $package): string => (string) realpath(dirname(__DIR__, 3) . '/' . $package . '/database/migrations'), ['core', 'admin', 'marketplace']),
            '--realpath' => true,
            '--force' => true,
        ]);
        expect($exit)->toBe(0)
            ->and(Schema::hasTable('capell_admin_permission_default_grants'))->toBeTrue();

        $tooLong = [];
        foreach (Schema::getTables() as $table) {
            $names = [
                ...array_column(Schema::getIndexes($table['name']), 'name'),
                ...array_filter(array_column(Schema::getForeignKeys($table['name']), 'name'), is_string(...)),
            ];
            foreach ($names as $name) {
                if (strlen((string) $name) > TableName::MAX_IDENTIFIER_LENGTH) {
                    $tooLong[] = $table['name'] . ': ' . $name;
                }
            }
        }

        expect($tooLong)->toBe([]);
    } finally {
        DB::setDefaultConnection($previous);
        DB::purge('prefixed_identifiers');
    }
});
