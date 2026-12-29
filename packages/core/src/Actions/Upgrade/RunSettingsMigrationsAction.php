<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Upgrade;

use Capell\Core\Data\MigrationRunResult;
use Capell\Core\Support\Migration\MigrateParameters;
use Capell\Core\Support\Process\KnownArtisanCommands;
use Illuminate\Support\Facades\Artisan;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

class RunSettingsMigrationsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  bool  $includePublished  run every pending settings migration when settings:migrate is absent;
     *                                  only a full capell:upgrade asks for this, so an unattended update never
     *                                  applies another package's settings changes
     */
    public function handle(bool $dryRun = false, bool $includePublished = false): MigrationRunResult
    {
        if ($dryRun) {
            return new MigrationRunResult(0, '[dry-run] would run the pending settings migrations');
        }

        if (KnownArtisanCommands::has('settings:migrate')) {
            $exit = Artisan::call('settings:migrate', ['--force' => true]);

            return new MigrationRunResult($exit, Artisan::output());
        }

        if (! $includePublished) {
            return new MigrationRunResult(0, 'settings:migrate not available — skipped');
        }

        // Spatie Settings has no settings:migrate command; it registers its migration paths with
        // Laravel's migrator. The upgrade's schema runs pass explicit paths, which leave those out,
        // so run the settings paths here or newly published settings never reach the database.
        $paths = $this->settingsMigrationPaths();

        if ($paths === []) {
            return new MigrationRunResult(0, 'No settings migration paths are configured.');
        }

        // Spatie's paths can include the host's own migrations folder.
        $parameters = MigrateParameters::for($paths);

        if ($parameters === null) {
            return new MigrationRunResult(0, 'No settings migrations to run.');
        }

        $exit = Artisan::call('migrate', $parameters);

        return new MigrationRunResult($exit, Artisan::output());
    }

    /** @return list<string> */
    private function settingsMigrationPaths(): array
    {
        $single = config('settings.migrations_path');
        $configured = is_string($single) && $single !== '' ? [$single] : config('settings.migrations_paths', []);

        // Capell publishes settings migrations to database/settings whatever Spatie is configured with.
        $paths = [...(is_array($configured) ? $configured : []), database_path('settings')];

        return array_values(array_unique(array_filter(
            $paths,
            static fn (mixed $path): bool => is_string($path) && is_dir($path),
        )));
    }
}
