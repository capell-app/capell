<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\PackageRegistry\CapellPackageLoader;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Packages\TrustedCorePackages;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Illuminate\Contracts\Foundation\Application;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Starts the packages that other processes installed in the one that asked for the installation, such as a command
 * of the application's own, a seeder or capell:cloud-bootstrap. What follows there needs their models and listeners.
 * Typed into a terminal, capell:install has nothing left to do with them and is spared the memory.
 */
final class StartPackagesInstalledElsewhereAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly Application $app, private readonly InstalledRuntimeLifecycle $lifecycle) {}

    /** @param list<string> $startedWith the packages that were installed when this process started */
    public function handle(array $startedWith): void
    {
        if ($this->lifecycle->isTheInstallerItself()) {
            return;
        }

        CapellCore::clearExtensionCache();
        $added = CapellCore::getPackages(sortByDependencies: true)
            ->filter(static fn (PackageData $package): bool => CapellCore::isPackageEnabled($package->name)
                && ! TrustedCorePackages::isCoreRuntimePackage($package->name)
                && ! in_array($package->name, $startedWith, true));

        if ($added->isEmpty()) {
            return;
        }

        $this->lifecycle->installerHasInstalled();
        $loader = new CapellPackageLoader(
            $this->app,
            $this->app->make(CapellPackageRegistry::class),
            runtimeRoleResolver: $this->app->make(RuntimeRoleResolver::class),
            receipts: $this->app->make(ExtensionContributionReceiptRegistry::class),
        );

        $this->app->make(PackageSurfaceRegistrar::class)->duringPackageInstallation(static function () use ($added, $loader): void {
            $added->each(static fn (PackageData $package) => $loader->refreshPackage($package));
        });
    }
}
