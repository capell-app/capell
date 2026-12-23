<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Extensions;

use Capell\Admin\Data\Extensions\ExtensionBundleData;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\InstallSiteTypes;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The bundles the Extensions screen offers before single packages. A bundle adds its recommended
 * packages, or, for a group with none recommended (the shop), its optional ones. The admin and
 * frontend every site type starts from are already part of any site that shows this screen.
 */
final class ResolveExtensionBundlesAction
{
    use AsFake;
    use AsObject;

    /** @return list<ExtensionBundleData> */
    public function handle(): array
    {
        $registered = CapellCore::getPackages();
        $bundles = [];

        foreach (resolve(InstallSiteTypes::class)->extensionBundles() as $key => $bundle) {
            $recommended = is_array($bundle['recommended'] ?? null) ? array_keys($bundle['recommended']) : [];
            $optional = is_array($bundle['optional'] ?? null) ? array_keys($bundle['optional']) : [];
            $packages = array_values(array_map(strval(...), $recommended !== [] ? $recommended : $optional));

            $installable = [];
            $toDownload = [];
            $installed = [];
            foreach ($packages as $name) {
                $package = $registered->get($name);
                match (true) {
                    ! $package instanceof PackageData => $toDownload[] = $name,
                    $package->isInstalled() => $installed[] = $name,
                    default => $installable[] = $name,
                };
            }

            $bundles[] = new ExtensionBundleData(
                key: (string) $key,
                label: (string) ($bundle['label'] ?? $key),
                // The suite description says what the whole bundle gives; the plain one describes a site without it.
                description: (string) ($bundle['suite_description'] ?? $bundle['description'] ?? ''),
                installable: $installable,
                toDownload: $toDownload,
                installed: $installed,
            );
        }

        return $bundles;
    }

    public function find(string $key): ?ExtensionBundleData
    {
        foreach ($this->handle() as $bundle) {
            if ($bundle->key === $key) {
                return $bundle;
            }
        }

        return null;
    }
}
