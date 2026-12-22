<?php

declare(strict_types=1);

namespace Capell\Core\Support\Migration;

use Capell\Core\Enums\Install\InstallMode;
use Illuminate\Database\Migrations\Migrator;

/**
 * Options for a `migrate` that Capell starts over whole folders. On an embedded install the host's folder can
 * hold copies of the migrations that change the host's own permission tables, left by an upgrade that stopped
 * after publishing. They stay where they are, but Capell does not run them.
 */
final class MigrateParameters
{
    /**
     * @param  string|list<string>|null  $paths  Absolute paths, or null for every path a plain `migrate` reads.
     * @return array<string, bool|string|list<string>>|null Null when nothing is left to run.
     */
    public static function for(string|array|null $paths = null): ?array
    {
        $parameters = ['--force' => true];
        if ($paths !== null) {
            $parameters += ['--path' => $paths, '--realpath' => true];
        }

        if (! InstallMode::isEmbedded()) {
            return $parameters;
        }

        $migrator = resolve(Migrator::class);
        $files = $migrator->getMigrationFiles($paths ?? [...$migrator->paths(), database_path('migrations')]);
        $kept = InstallMode::withoutHostPermissionMigrationFiles($files);

        if (count($kept) === count($files)) {
            return $parameters;
        }

        // An empty --path falls back to every registered Laravel migration path.
        return $kept === [] ? null : ['--force' => true, '--path' => array_values($kept), '--realpath' => true];
    }
}
