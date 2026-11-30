<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Upgrade;

use Capell\Core\Data\MigrationRunResult;
use Illuminate\Support\Facades\Artisan;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

class RunSettingsMigrationsAction
{
    use AsFake;
    use AsObject;

    public function handle(bool $dryRun = false): MigrationRunResult
    {
        if ($dryRun) {
            return new MigrationRunResult(0, '[dry-run] would run the pending settings migrations');
        }

        if (array_key_exists('settings:migrate', Artisan::all())) {
            $exit = Artisan::call('settings:migrate', ['--force' => true]);

            return new MigrationRunResult($exit, Artisan::output());
        }

        // Spatie Settings has no settings:migrate command; it registers its migration paths with
        // Laravel's migrator. The upgrade's schema runs pass explicit paths, which leave those out,
        // so run the settings paths here or newly published settings never reach the database.
        $paths = $this->settingsMigrationPaths();

        if ($paths === []) {
            return new MigrationRunResult(0, 'No settings migration paths are configured.');
        }

        $exit = Artisan::call('migrate', [
            '--force' => true,
            '--path' => $paths,
            '--realpath' => true,
        ]);

        return new MigrationRunResult($exit, Artisan::output());
    }

    /** @return list<string> */
    private function settingsMigrationPaths(): array
    {
        $single = config('settings.migrations_path');
        $configured = is_string($single) && $single !== '' ? [$single] : config('settings.migrations_paths', []);

        return array_values(array_filter(
            is_array($configured) ? $configured : [],
            static fn (mixed $path): bool => is_string($path) && is_dir($path),
        ));
    }
}
