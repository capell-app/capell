<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Extensions;

use Capell\Admin\Data\Extensions\ExtensionBundleData;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\Permissions\SyncAdminPermissionsAfterExtensionInstallAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Installs the packages of a bundle that this application already has, in dependency order, and
 * returns how many it installed. Packages Composer has to add are left to the bundle's command.
 */
final class InstallExtensionBundleAction
{
    use AsFake;
    use AsObject;

    public function handle(ExtensionBundleData $bundle): int
    {
        $count = 0;

        foreach (CapellCore::getPackages(sortByDependencies: true) as $name => $package) {
            if (! $package instanceof PackageData) {
                continue;
            }

            if (! in_array($name, $bundle->installable, true)) {
                continue;
            }

            if ($package->isInstalled()) {
                continue;
            }

            InstallPackageAction::run($package);
            $count++;
        }

        if ($count > 0) {
            SyncAdminPermissionsAfterExtensionInstallAction::run();
        }

        return $count;
    }
}
