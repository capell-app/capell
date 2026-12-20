<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

final class PublishVendorMigrationsAction
{
    use AsFake;
    use AsObject;

    private const string PERMISSION_TABLES_MIGRATION = 'create_permission_tables';

    /** @var array<string, string> */
    private const array FOLLOW_UP_BASE_MIGRATIONS = [
        'add_event_column_to_activity_log' => 'create_activity_log',
        'add_batch_uuid_column_to_activity_log' => 'create_activity_log',
    ];

    /**
     * @param  list<string>  $only  Migration names to publish (for example `create_settings_table`); every vendor migration when empty.
     */
    public function handle(ProgressReporter $reporter, array $only = []): void
    {
        $reporter->step('Publishing vendor migrations…');
        $embedded = InstallMode::isEmbedded();

        foreach ($this->stubs() as [$migrationName, $stubRelativePath, $targetName, $successLabel]) {
            if ($only !== [] && ! in_array($migrationName, $only, true)) {
                continue;
            }

            // An embedded install never creates the host's permission tables, and never moves or
            // deletes a migration file the host published: it only adds a stub nobody has published.
            if ($embedded && ($migrationName === self::PERMISSION_TABLES_MIGRATION || $this->hostHasMigration($migrationName, $targetName))) {
                continue;
            }

            if ($this->registeredPathSuppliesMigration($migrationName) || $this->registeredPathOwnsBaseTable($migrationName)) {
                $this->removePendingCanonicalMigration($targetName);

                continue;
            }

            if ($this->canonicalMigrationExists($targetName)) {
                $canonicalMigrationPath = database_path('migrations/' . $targetName);

                if (! $this->migrationFileHasRun($canonicalMigrationPath) && $this->nonCanonicalMigrationHasRun($migrationName, $targetName)) {
                    File::delete($canonicalMigrationPath);

                    continue;
                }

                $this->removePendingNonCanonicalMigrations($migrationName, $targetName);

                continue;
            }

            $existingMigrationPath = $this->pendingNonCanonicalMigrationPath($migrationName, $targetName);

            if ($existingMigrationPath !== null) {
                File::move($existingMigrationPath, database_path('migrations/' . $targetName));
                $reporter->report($successLabel);

                continue;
            }

            if ($this->migrationHasRun($migrationName)) {
                continue;
            }

            $stubPath = $this->resolveStubPath($stubRelativePath);

            if ($stubPath === null) {
                // A later install step may supply this stub; v5 also consolidates the v4 activity column stubs.
                continue;
            }

            $destinationPath = database_path('migrations/' . $targetName);
            $source = File::get($stubPath);
            $prepared = PrepareVendorTableMigrationAction::run($migrationName, $source);
            File::ensureDirectoryExists(dirname($destinationPath));
            $written = File::put($destinationPath, $prepared);
            throw_unless($written === strlen((string) $prepared), RuntimeException::class, 'Failed to publish vendor migration: ' . $targetName);

            // Permissions stub is critical — the page_role_restrictions migration needs it.
            throw_if($migrationName === self::PERMISSION_TABLES_MIGRATION && ! File::exists($destinationPath), RuntimeException::class, 'Failed to publish Spatie permission migrations. '
            . 'The capell_app/page_role_restrictions migration depends on the roles table. '
            . 'Run `php artisan vendor:publish --tag=permission-migrations --force` manually and re-run the installer.');

            $reporter->report($successLabel);
        }
    }

    /**
     * Each entry: [migration-name-check, stub-relative-path, target-name, success-label].
     * Stubs that live in packages not yet required (e.g. admin) are silently
     * skipped - a second publish step runs after require-extra-packages.
     *
     * @return list<array{string, string, string, string}>
     */
    private function stubs(): array
    {
        return [
            [
                'create_settings_table',
                'vendor/spatie/laravel-settings/database/migrations/create_settings_table.php.stub',
                '2026_05_10_190823_create_settings_table.php',
                '✓ Settings migrations published',
            ],
            [
                'create_permission_tables',
                'vendor/spatie/laravel-permission/database/migrations/create_permission_tables.php.stub',
                '2026_05_10_190824_create_permission_tables.php',
                '✓ Permission migrations published',
            ],
            [
                'create_activity_log',
                'vendor/spatie/laravel-activitylog/database/migrations/create_activity_log_table.php.stub',
                '2026_05_10_190825_create_activity_log_table.php',
                '✓ Activity log migrations published',
            ],
            [
                'create_media_table',
                'vendor/spatie/laravel-medialibrary/database/migrations/create_media_table.php.stub',
                '2026_05_10_190826_create_media_table.php',
                '✓ Media library migrations published',
            ],
            [
                'create_tag_tables',
                'vendor/spatie/laravel-tags/database/migrations/create_tag_tables.php.stub',
                '2026_05_10_190827_create_tag_tables.php',
                '✓ Tag migrations published',
            ],
            [
                'create_queue_monitors',
                'vendor/croustibat/filament-jobs-monitor/database/migrations/create_filament-jobs-monitor_table.php.stub',
                '2026_05_29_000001_create_queue_monitors_table.php',
                '✓ Queue monitor migrations published',
            ],
            [
                'add_event_column_to_activity_log',
                'vendor/spatie/laravel-activitylog/database/migrations/add_event_column_to_activity_log_table.php.stub',
                '2026_05_10_190828_add_event_column_to_activity_log_table.php',
                '✓ Activity log event migration published',
            ],
            [
                'add_batch_uuid_column_to_activity_log',
                'vendor/spatie/laravel-activitylog/database/migrations/add_batch_uuid_column_to_activity_log_table.php.stub',
                '2026_05_10_190829_add_batch_uuid_column_to_activity_log_table.php',
                '✓ Activity log batch migration published',
            ],
        ];
    }

    private function resolveStubPath(string $stubRelativePath): ?string
    {
        $basePathStub = base_path($stubRelativePath);
        if (File::exists($basePathStub)) {
            return $basePathStub;
        }

        $packageDirectory = implode('/', array_slice(explode('/', $stubRelativePath), 0, 3));
        if (File::isDirectory(base_path($packageDirectory))) {
            // A host package can deliberately omit old stubs (Activity Log v5 consolidates v4 columns).
            // Never borrow a different version's migration from Core's development dependencies.
            return null;
        }

        $projectPathStub = realpath(__DIR__ . '/../../../../../' . $stubRelativePath);

        return $projectPathStub !== false ? $projectPathStub : null;
    }

    /**
     * A migration path registered with the migrator (a host package or a workbench fixture) that
     * already supplies this vendor migration would create the same table a second time, so the
     * vendor stub must not also be published. Only the application's own migrations directory
     * is ever modified; registered paths belong to their owners.
     */
    private function registeredPathSuppliesMigration(string $name): bool
    {
        if (class_exists(Str::studly($name))) {
            return false;
        }

        $applicationPath = realpath(database_path('migrations')) ?: database_path('migrations');
        $pattern = '/^\d{4}_\d{2}_\d{2}_\d{6}_' . preg_quote($this->migrationFilename($name), '/') . '\.php$/';

        foreach (resolve(Migrator::class)->paths() as $path) {
            if ((realpath($path) ?: $path) === $applicationPath) {
                continue;
            }

            $found = glob(rtrim($path, '/') . '/*.php');

            foreach ($found !== false ? $found : [] as $file) {
                if (preg_match($pattern, basename($file)) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Follow-up stubs only evolve a table Capell published itself. When a registered path supplies
     * the base table, that path owns its schema and the follow-up would add columns twice.
     */
    private function registeredPathOwnsBaseTable(string $name): bool
    {
        $baseName = self::FOLLOW_UP_BASE_MIGRATIONS[$name] ?? null;

        return $baseName !== null && $this->registeredPathSuppliesMigration($baseName);
    }

    private function hostHasMigration(string $migrationName, string $targetName): bool
    {
        if ($this->registeredPathSuppliesMigration($migrationName)) {
            return true;
        }

        if ($this->registeredPathOwnsBaseTable($migrationName)) {
            return true;
        }

        if ($this->canonicalMigrationExists($targetName)) {
            return true;
        }

        if ($this->matchingMigrationPaths($migrationName) !== []) {
            return true;
        }

        return $this->migrationHasRun($migrationName);
    }

    private function removePendingCanonicalMigration(string $targetName): void
    {
        $canonicalMigrationPath = database_path('migrations/' . $targetName);

        if ($this->canonicalMigrationExists($targetName) && ! $this->migrationFileHasRun($canonicalMigrationPath)) {
            File::delete($canonicalMigrationPath);
        }
    }

    private function canonicalMigrationExists(string $targetName): bool
    {
        return File::exists(database_path('migrations/' . $targetName));
    }

    private function pendingNonCanonicalMigrationPath(string $name, string $targetName): ?string
    {
        foreach ($this->matchingMigrationPaths($name) as $migrationPath) {
            if (basename($migrationPath) === $targetName) {
                continue;
            }

            if (! $this->migrationFileHasRun($migrationPath)) {
                return $migrationPath;
            }
        }

        return null;
    }

    private function removePendingNonCanonicalMigrations(string $name, string $targetName): void
    {
        foreach ($this->matchingMigrationPaths($name) as $migrationPath) {
            if (basename($migrationPath) === $targetName) {
                continue;
            }

            if ($this->migrationFileHasRun($migrationPath)) {
                continue;
            }

            File::delete($migrationPath);
        }
    }

    /**
     * Voyager ships its own create_settings_table migration. A matching name does not prove the
     * Spatie settings table exists when a configured table name separates the two.
     */
    private function sharedNameTargetIsMissing(string $name): bool
    {
        if ($name !== 'create_settings_table') {
            return false;
        }

        $table = config('settings.repositories.database.table');

        return is_string($table) && $table !== 'settings' && ! $this->tableExists($table);
    }

    private function migrationHasRun(string $name): bool
    {
        if ($this->sharedNameTargetIsMissing($name)) {
            return false;
        }

        foreach ($this->matchingMigrationPaths($name) as $migrationPath) {
            if ($this->migrationFileHasRun($migrationPath)) {
                return true;
            }
        }

        if (! $this->tableExists('migrations')) {
            return false;
        }

        $filename = $this->migrationFilename($name);

        return DB::table('migrations')
            ->pluck('migration')
            ->contains(
                fn (mixed $migration): bool => preg_match(
                    '/^\d{4}_\d{2}_\d{2}_\d{6}_' . preg_quote($filename, '/') . '$/',
                    (string) $migration,
                ) === 1,
            );
    }

    private function nonCanonicalMigrationHasRun(string $name, string $targetName): bool
    {
        if ($this->sharedNameTargetIsMissing($name)) {
            return false;
        }

        foreach ($this->matchingMigrationPaths($name) as $migrationPath) {
            if (basename($migrationPath) === $targetName) {
                continue;
            }

            if ($this->migrationFileHasRun($migrationPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function matchingMigrationPaths(string $name): array
    {
        $className = Str::studly($name);
        if (class_exists($className)) {
            return [];
        }

        $filename = $this->migrationFilename($name);

        $found = glob(database_path('migrations/*.php'));
        $files = $found !== false ? $found : [];

        $matchingFiles = [];
        foreach ($files as $file) {
            if (preg_match(
                '/^\d{4}_\d{2}_\d{2}_\d{6}_' . preg_quote($filename, '/') . '\.php$/',
                basename($file),
            )) {
                $matchingFiles[] = $file;
            }
        }

        sort($matchingFiles);

        return $matchingFiles;
    }

    /**
     * A Cloud build publishes migrations before any database is attached, or while the configured one
     * cannot be reached. A table that cannot be looked up has not been migrated, so report it as missing
     * instead of failing the build; the deploy's migrate step then runs the published files.
     */
    private function tableExists(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (QueryException) {
            return false;
        }
    }

    private function migrationFileHasRun(string $migrationPath): bool
    {
        if (! $this->tableExists('migrations')) {
            return false;
        }

        return DB::table('migrations')
            ->where('migration', pathinfo($migrationPath, PATHINFO_FILENAME))
            ->exists();
    }

    private function migrationFilename(string $name): string
    {
        $filename = Str::snake($name);
        if (! str_ends_with($filename, '_table') && ! str_ends_with($filename, '_tables')) {
            $filename .= '_table';
        }

        return $filename;
    }
}
