<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Support\Console\StoredCommandList;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Capell\Core\ThemeStudio\Discovery\LocalAppThemeDefinitionRepository;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;

/**
 * A production web request may not work out the packages for itself, so every page fails while the cache is missing.
 * That is why this command writes the new cache over the old one instead of deleting it first: visitors keep the old
 * one until the new one is there, also when it cannot be built. `--only-clear` leaves the cache deleted, for a deploy
 * step that builds it separately later in the same pipeline.
 */
final class PackageClearCacheCommand extends Command
{
    protected $description = 'Build the generated Capell package cache files again, or only remove them with --only-clear';

    protected $signature = 'capell:package-cache:clear {--only-clear : Remove the cache without building it again. A production site fails until it is built}';

    public function handle(Filesystem $files): int
    {
        $cachePaths = [
            $this->laravel->bootstrapPath('cache/capell-package-manifests.php'),
            $this->laravel->bootstrapPath('cache/capell-theme-chain.php'),
            resolve(LocalAppThemeDefinitionRepository::class)->cachePath(),
            resolve(StoredCommandList::class)->path(),
            $this->laravel->bootstrapPath('cache/' . PackageCacheFreshness::IDENTITY_FILE),
        ];

        $runtimeRoleCachePath = $this->laravel->bootstrapPath('cache/capell-runtime');
        $found = array_filter([...$cachePaths, $runtimeRoleCachePath], file_exists(...)) !== [];

        if (! $this->option('only-clear') && ($found || $this->laravel->environment('production'))) {
            return $this->call('capell:package-cache');
        }

        if (! $found) {
            $this->components->warn('No Capell package cache files found.');

            return self::SUCCESS;
        }

        $files->delete($cachePaths);
        $files->deleteDirectory($runtimeRoleCachePath);

        $this->components->info('Capell package cache files cleared.');

        return self::SUCCESS;
    }
}
