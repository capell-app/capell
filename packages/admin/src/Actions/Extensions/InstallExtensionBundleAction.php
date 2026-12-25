<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Extensions;

use Capell\Admin\Data\Extensions\ExtensionBundleData;
use Capell\Admin\Data\Extensions\InstalledExtensionBundleData;
use Capell\Core\Actions\Extensions\InstallAndSetUpExtensionAction;
use Capell\Core\Actions\Permissions\SyncAdminPermissionsAfterExtensionInstallAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\Permissions\AddedExtensionsData;
use Capell\Core\Facades\CapellCore;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Installs the packages of a bundle that this application already has, in dependency order, and
 * returns how many it installed and who can use them. Packages Composer has to add are left to the bundle's command.
 */
final class InstallExtensionBundleAction
{
    use AsFake;
    use AsObject;

    public function handle(ExtensionBundleData $bundle): InstalledExtensionBundleData
    {
        $packages = [];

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

            $packages[] = $package;
        }

        if ($packages === []) {
            return new InstalledExtensionBundleData(count: 0);
        }

        $added = AddedExtensionsData::before($packages);

        $unfinished = [];

        foreach ($packages as $package) {
            $unfinished[] = InstallAndSetUpExtensionAction::run($package);
        }

        return new InstalledExtensionBundleData(
            count: count($packages),
            access: SyncAdminPermissionsAfterExtensionInstallAction::run($added)->access,
            unfinished: array_values(array_filter($unfinished)),
        );
    }
}
