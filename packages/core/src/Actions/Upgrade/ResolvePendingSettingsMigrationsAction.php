<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Upgrade;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Migration\MigrationFileScanner;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ResolvePendingSettingsMigrationsAction
{
    use AsFake;
    use AsObject;

    /**
     * The settings migrations the upgrade publishes and then runs: Core's, each installed package's and any already
     * in the application. They are recorded beside the schema migrations.
     *
     * @param  array<array-key, string>  $ran
     * @return array<string, string>
     */
    public function handle(array $ran): array
    {
        $names = [...CapellCore::getSettingMigrations(), ...MigrationFileScanner::names(database_path('settings'), includeStubs: false)];
        foreach (CapellCore::getInstalledPackages() as $package) {
            if ($package->path !== null) {
                array_push($names, ...MigrationFileScanner::names($package->path . '/database/settings'));
            }
        }

        $pending = array_values(array_diff(InstallMode::withoutHostPermissionMigrations(array_values(array_unique($names))), $ran));
        sort($pending);

        return array_combine($pending, $pending);
    }
}
