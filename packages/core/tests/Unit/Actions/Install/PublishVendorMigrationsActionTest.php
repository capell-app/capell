<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\PublishVendorMigrationsAction;
use Capell\Core\Support\Install\NullProgressReporter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Query\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

function withIsolatedVendorDependencyMigrationFiles(Closure $callback): mixed
{
    $migrationDirectory = database_path('migrations');
    File::ensureDirectoryExists($migrationDirectory);

    $migrationSuffixes = [
        'create_settings_table',
        'create_permission_tables',
        'create_activity_log_table',
        'create_media_table',
        'create_tag_tables',
        'add_event_column_to_activity_log_table',
        'add_batch_uuid_column_to_activity_log_table',
    ];

    $originalMigrationRows = DB::table('migrations')
        ->where(function (Builder $query) use ($migrationSuffixes): void {
            foreach ($migrationSuffixes as $migrationSuffix) {
                $query->orWhere('migration', 'like', '%_' . $migrationSuffix);
            }
        })
        ->get(['migration', 'batch'])
        ->map(fn (stdClass $migration): array => [
            'migration' => $migration->migration,
            'batch' => $migration->batch,
        ])
        ->all();

    $originalFiles = [];
    foreach ($migrationSuffixes as $migrationSuffix) {
        DB::table('migrations')
            ->where('migration', 'like', '%_' . $migrationSuffix)
            ->delete();

        foreach (File::glob($migrationDirectory . '/*_' . $migrationSuffix . '.php') ?? [] as $migrationPath) {
            $originalFiles[$migrationPath] = File::get($migrationPath);
            File::delete($migrationPath);
        }
    }

    try {
        return $callback($migrationDirectory);
    } finally {
        foreach ($migrationSuffixes as $migrationSuffix) {
            foreach (File::glob($migrationDirectory . '/*_' . $migrationSuffix . '.php') ?? [] as $migrationPath) {
                File::delete($migrationPath);
            }

            DB::table('migrations')
                ->where('migration', 'like', '%_' . $migrationSuffix)
                ->delete();
        }

        foreach ($originalFiles as $migrationPath => $contents) {
            File::put($migrationPath, $contents);
        }

        foreach ($originalMigrationRows as $migrationRow) {
            DB::table('migrations')->insert($migrationRow);
        }
    }
}

/** Runs the callback in an empty host application with its own vendor, migrations and database. */
function withVendorMigrationHost(Closure $callback): void
{
    $originalBasePath = app()->basePath();
    $originalDatabasePath = app()->databasePath();
    $originalConnection = DB::getDefaultConnection();
    $originalMigrator = resolve('migrator');
    $sandbox = storage_path('framework/testing/vendor-migration-host-' . bin2hex(random_bytes(8)));
    File::ensureDirectoryExists($sandbox . '/host');
    File::ensureDirectoryExists($sandbox . '/migrations');
    config()->set('database.connections.vendor_migration_host', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    DB::setDefaultConnection('vendor_migration_host');
    app()->setBasePath($sandbox . '/host');
    app()->useDatabasePath($sandbox);
    // The packages of this repository register their migration folders; an empty host has none.
    app()->instance('migrator', new Migrator(resolve('migration.repository'), resolve(ConnectionResolverInterface::class), resolve(Filesystem::class), resolve(Dispatcher::class)));

    try {
        $callback($sandbox . '/host');
    } finally {
        app()->instance('migrator', $originalMigrator);
        app()->setBasePath($originalBasePath);
        app()->useDatabasePath($originalDatabasePath);
        DB::setDefaultConnection($originalConnection);
        DB::purge('vendor_migration_host');
        File::deleteDirectory($sandbox);
    }
}

it('does not publish authentication log vendor migrations from core', function (): void {
    withVendorMigrationHost(function (string $hostPath): void {
        $packageMigrations = $hostPath . '/vendor/rappasoft/laravel-authentication-log/database/migrations';
        File::ensureDirectoryExists($packageMigrations);
        File::put($packageMigrations . '/create_authentication_log_table.php.stub', '<?php');

        PublishVendorMigrationsAction::run(new NullProgressReporter);

        expect(implode("\n", array_map(basename(...), File::glob(database_path('migrations/*.php')))))
            ->toContain('create_settings_table')
            ->not->toContain('authentication_log')
            ->not->toContain('login_audit');
    });
});

it('normalizes a pending Spatie media migration to Capell canonical order', function (): void {
    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        $spatiePublishedMigrationPath = $migrationDirectory . '/2035_01_01_000000_create_media_table.php';
        $canonicalMigrationPath = $migrationDirectory . '/2026_05_10_190826_create_media_table.php';

        $migrationContent = "<?php\n\ndeclare(strict_types=1);\n";
        File::put($spatiePublishedMigrationPath, $migrationContent);

        PublishVendorMigrationsAction::run(new NullProgressReporter);

        expect(File::exists($spatiePublishedMigrationPath))->toBeFalse()
            ->and(File::exists($canonicalMigrationPath))->toBeTrue()
            ->and(File::get($canonicalMigrationPath))->toBe($migrationContent);
    });
});

it('leaves a Spatie media migration alone when it already ran', function (): void {
    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        $spatiePublishedMigrationPath = $migrationDirectory . '/2035_01_01_000000_create_media_table.php';
        $canonicalMigrationPath = $migrationDirectory . '/2026_05_10_190826_create_media_table.php';

        File::put($spatiePublishedMigrationPath, "<?php\n\ndeclare(strict_types=1);\n");

        DB::table('migrations')->insert([
            'migration' => '2035_01_01_000000_create_media_table',
            'batch' => 1,
        ]);

        try {
            PublishVendorMigrationsAction::run(new NullProgressReporter);

            expect(File::exists($spatiePublishedMigrationPath))->toBeTrue()
                ->and(File::exists($canonicalMigrationPath))->toBeFalse();
        } finally {
            DB::table('migrations')
                ->where('migration', '2035_01_01_000000_create_media_table')
                ->delete();
        }
    });
});

it('does not republish a canonical vendor migration when a matching migration row already exists', function (): void {
    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        $canonicalMigrationPath = $migrationDirectory . '/2026_05_10_190826_create_media_table.php';

        DB::table('migrations')->insert([
            'migration' => '2035_01_01_000000_create_media_table',
            'batch' => 1,
        ]);

        try {
            PublishVendorMigrationsAction::run(new NullProgressReporter);

            expect(File::exists($canonicalMigrationPath))->toBeFalse();
        } finally {
            DB::table('migrations')
                ->where('migration', '2035_01_01_000000_create_media_table')
                ->delete();
        }
    });
});

it('does not publish the Spatie settings migration when a registered migration path already supplies it', function (): void {
    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        $registeredDirectory = sys_get_temp_dir() . '/capell-registered-migrations-' . uniqid();
        File::ensureDirectoryExists($registeredDirectory);
        $registeredMigrationPath = $registeredDirectory . '/2025_11_20_000000_create_settings_table.php';
        File::put($registeredMigrationPath, "<?php\n\ndeclare(strict_types=1);\n");
        resolve('migrator')->path($registeredDirectory);

        try {
            PublishVendorMigrationsAction::run(new NullProgressReporter);

            expect(File::exists($migrationDirectory . '/2026_05_10_190823_create_settings_table.php'))->toBeFalse()
                ->and(File::exists($registeredMigrationPath))->toBeTrue();
        } finally {
            File::deleteDirectory($registeredDirectory);
        }
    });
});

it('removes a pending published settings migration when a registered migration path already supplies it', function (): void {
    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        $registeredDirectory = sys_get_temp_dir() . '/capell-registered-migrations-' . uniqid();
        File::ensureDirectoryExists($registeredDirectory);
        $registeredMigrationPath = $registeredDirectory . '/2025_11_20_000000_create_settings_table.php';
        $canonicalMigrationPath = $migrationDirectory . '/2026_05_10_190823_create_settings_table.php';
        File::put($registeredMigrationPath, "<?php\n\ndeclare(strict_types=1);\n");
        File::put($canonicalMigrationPath, "<?php\n\ndeclare(strict_types=1);\n");
        resolve('migrator')->path($registeredDirectory);

        try {
            PublishVendorMigrationsAction::run(new NullProgressReporter);

            expect(File::exists($canonicalMigrationPath))->toBeFalse()
                ->and(File::exists($registeredMigrationPath))->toBeTrue();
        } finally {
            File::deleteDirectory($registeredDirectory);
        }
    });
});

it('does not publish activity log follow-up migrations when a registered path supplies the activity log table', function (): void {
    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        $registeredDirectory = sys_get_temp_dir() . '/capell-registered-migrations-' . uniqid();
        File::ensureDirectoryExists($registeredDirectory);
        File::put($registeredDirectory . '/2025_08_02_100000_create_activity_log_table.php', "<?php\n\ndeclare(strict_types=1);\n");
        resolve('migrator')->path($registeredDirectory);

        try {
            PublishVendorMigrationsAction::run(new NullProgressReporter);

            expect(File::exists($migrationDirectory . '/2026_05_10_190828_add_event_column_to_activity_log_table.php'))->toBeFalse()
                ->and(File::exists($migrationDirectory . '/2026_05_10_190829_add_batch_uuid_column_to_activity_log_table.php'))->toBeFalse();
        } finally {
            File::deleteDirectory($registeredDirectory);
        }
    });
});

it('removes a pending canonical vendor migration when a non-canonical one already ran', function (): void {
    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        $spatiePublishedMigrationPath = $migrationDirectory . '/2035_01_01_000000_create_media_table.php';
        $canonicalMigrationPath = $migrationDirectory . '/2026_05_10_190826_create_media_table.php';

        File::put($spatiePublishedMigrationPath, "<?php\n\ndeclare(strict_types=1);\n");
        File::put($canonicalMigrationPath, "<?php\n\ndeclare(strict_types=1);\n");

        DB::table('migrations')->insert([
            'migration' => '2035_01_01_000000_create_media_table',
            'batch' => 1,
        ]);

        try {
            PublishVendorMigrationsAction::run(new NullProgressReporter);

            expect(File::exists($spatiePublishedMigrationPath))->toBeTrue()
                ->and(File::exists($canonicalMigrationPath))->toBeFalse();
        } finally {
            DB::table('migrations')
                ->where('migration', '2035_01_01_000000_create_media_table')
                ->delete();
        }
    });
});

it('keeps the Spatie settings migration when only a same-named Voyager settings migration ran', function (): void {
    $published = File::glob(database_path('migrations/*.php'));

    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        config()->set('settings.repositories.database.table', 'capell_test_spatie_settings');
        $voyagerMigrationPath = $migrationDirectory . '/2016_10_21_190000_create_settings_table.php';
        $canonicalMigrationPath = $migrationDirectory . '/2026_05_10_190823_create_settings_table.php';
        File::put($voyagerMigrationPath, "<?php\n\ndeclare(strict_types=1);\n");
        File::put($canonicalMigrationPath, "<?php\n\ndeclare(strict_types=1);\n");
        DB::table('migrations')->insert(['migration' => '2016_10_21_190000_create_settings_table', 'batch' => 1]);

        PublishVendorMigrationsAction::run(new NullProgressReporter);

        expect(File::exists($canonicalMigrationPath))->toBeTrue();
    });

    // The action publishes every vendor migration; one left behind runs in a later test of this process.
    expect(File::glob(database_path('migrations/*.php')))->toBe($published);
});

it('publishes host activity log column migrations when the base activity log migration already exists', function (): void {
    withVendorMigrationHost(function (string $hostPath): void {
        $hostMigrations = $hostPath . '/vendor/spatie/laravel-activitylog/database/migrations';
        File::ensureDirectoryExists($hostMigrations);
        $stubs = ['add_event_column_to_activity_log_table', 'add_batch_uuid_column_to_activity_log_table'];
        foreach ($stubs as $name) {
            File::put($hostMigrations . '/' . $name . '.php.stub', '<?php /* host ' . $name . ' */');
        }

        File::put(database_path('migrations/2026_01_01_000000_create_activity_log_table.php'), '<?php /* existing activity log */');

        PublishVendorMigrationsAction::run(new NullProgressReporter);
        foreach ($stubs as $name) {
            $paths = File::glob(database_path('migrations/*_' . $name . '.php')) ?: [];
            expect($paths)->toHaveCount(1)
                ->and(File::get($paths[0]))->toBe('<?php /* host ' . $name . ' */');
        }
    });
});

it('publishes the media library migration before Capell media indexes run', function (): void {
    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        $existingFiles = File::glob($migrationDirectory . '/*.php') ?? [];

        PublishVendorMigrationsAction::run(new NullProgressReporter);

        $currentFiles = File::glob($migrationDirectory . '/*.php') ?? [];
        $newFiles = array_values(array_diff($currentFiles, $existingFiles));
        $newFilenames = array_map(basename(...), $newFiles);

        expect(implode("\n", $newFilenames))
            ->toContain('create_media_table.php');
    });
});

it('publishes tag tables before package tag migrations run', function (): void {
    $migrationDirectory = database_path('migrations');
    $stubDirectory = base_path('vendor/spatie/laravel-tags/database/migrations');
    $stubPath = $stubDirectory . '/create_tag_tables.php.stub';
    $createdStub = false;

    File::ensureDirectoryExists($migrationDirectory);

    foreach (File::glob($migrationDirectory . '/*_create_tag_tables.php') ?? [] as $tagMigration) {
        File::delete($tagMigration);
    }

    if (! File::exists($stubPath)) {
        File::ensureDirectoryExists($stubDirectory);
        File::put($stubPath, <<<'PHP'
<?php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
Schema::create('tags', function (Blueprint $table) { $table->id(); });
Schema::create('taggables', function (Blueprint $table) { $table->foreignId('tag_id')->constrained(); });
PHP);

        $createdStub = true;
    }

    $existingFiles = File::glob($migrationDirectory . '/*.php') ?? [];

    try {
        PublishVendorMigrationsAction::run(new NullProgressReporter);

        $currentFiles = File::glob($migrationDirectory . '/*.php') ?? [];
        $newFiles = array_values(array_diff($currentFiles, $existingFiles));
        $newFilenames = array_map(basename(...), $newFiles);

        expect(implode("\n", $newFilenames))
            ->toContain('create_tag_tables.php');
    } finally {
        $currentFiles = File::glob($migrationDirectory . '/*.php') ?? [];
        $filesToDelete = array_diff($currentFiles, $existingFiles);

        foreach ($filesToDelete as $fileToDelete) {
            File::delete($fileToDelete);
        }

        if ($createdStub) {
            File::delete($stubPath);
        }
    }
});

it('publishes no tag migration when the tags package has not supplied the vendor stub', function (): void {
    $migrationDirectory = database_path('migrations');
    $stubPath = base_path('vendor/spatie/laravel-tags/database/migrations/create_tag_tables.php.stub');

    expect(File::exists($stubPath))->toBeFalse();

    File::ensureDirectoryExists($migrationDirectory);

    $existingFiles = File::glob($migrationDirectory . '/*.php') ?? [];

    try {
        PublishVendorMigrationsAction::run(new NullProgressReporter);

        $newFilenames = array_map(
            basename(...),
            array_values(array_diff(File::glob($migrationDirectory . '/*.php') ?? [], $existingFiles)),
        );

        expect(implode("\n", $newFilenames))->not->toContain('create_tag_tables');
    } finally {
        foreach (array_diff(File::glob($migrationDirectory . '/*.php') ?? [], $existingFiles) as $fileToDelete) {
            File::delete($fileToDelete);
        }
    }
})->skip(fn (): bool => File::exists(base_path('vendor/spatie/laravel-tags/database/migrations/create_tag_tables.php.stub')), 'The tags package is installed in this host.');

it('does not require spatie/laravel-tags from Core', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['require'])->not->toHaveKey('spatie/laravel-tags');
});

it('does not borrow a missing stub from another installed version of a host vendor package', function (): void {
    withVendorMigrationHost(function (string $hostPath): void {
        File::ensureDirectoryExists($hostPath . '/vendor/spatie/laravel-medialibrary');

        PublishVendorMigrationsAction::run(new NullProgressReporter, only: ['create_media_table', 'create_settings_table']);

        // The settings package is not in this host at all, so its migration still comes from Core's own copy.
        expect(File::glob(database_path('migrations/*_create_media_table.php')))->toBe([])
            ->and(File::glob(database_path('migrations/*_create_settings_table.php')))->toHaveCount(1);
    });
});

it('publishes a vendor migration while the database cannot be reached', function (): void {
    // A Cloud build runs capell:frontend-install before any database is attached or reachable.
    withIsolatedVendorDependencyMigrationFiles(function (string $migrationDirectory): void {
        $originalConnection = config('database.default');

        config([
            'database.connections.unreachable' => [
                'driver' => 'sqlite',
                'database' => sys_get_temp_dir() . '/capell-no-such-directory-' . uniqid() . '/database.sqlite',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
            'database.default' => 'unreachable',
        ]);

        try {
            PublishVendorMigrationsAction::run(new NullProgressReporter, only: ['create_settings_table']);
        } finally {
            config(['database.default' => $originalConnection]);
            DB::purge('unreachable');
        }

        expect(File::exists($migrationDirectory . '/2026_05_10_190823_create_settings_table.php'))->toBeTrue();
    });
});
