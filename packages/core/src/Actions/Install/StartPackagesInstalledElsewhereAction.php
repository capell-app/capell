<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Contracts\ProgressReporter;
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
use Throwable;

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
    public function handle(array $startedWith, ProgressReporter $reporter): void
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

        $loader = new CapellPackageLoader(
            $this->app,
            $this->app->make(CapellPackageRegistry::class),
            runtimeRoleResolver: $this->app->make(RuntimeRoleResolver::class),
            receipts: $this->app->make(ExtensionContributionReceiptRegistry::class),
        );

        /** @var list<string> $stopped */
        $stopped = [];
        $register = static function () use ($added, $loader, &$stopped): void {
            foreach ($added as $package) {
                try {
                    $loader->refreshPackage($package);
                } catch (Throwable $throwable) {
                    report($throwable);
                    $stopped[] = $package->name;
                }
            }
        };

        try {
            $this->app->make(PackageSurfaceRegistrar::class)->duringPackageInstallation(function () use ($added, $register): void {
                // All are registered before the first one starts, as when an application starts.
                $this->lifecycle->duringProviderRegistration($register, $added->keys()->first());
            });
        } catch (Throwable $throwable) {
            // The installation itself is finished, and every later process starts the packages anew.
            report($throwable);
            $failed = $added->keys()->filter(fn (string $name): bool => $this->lifecycle->packageFailed($name));
            array_push($stopped, ...($failed->isEmpty() ? $added->keys() : $failed)->all());
        }

        if ($stopped !== []) {
            $reporter->error(__('capell-core::install.not_started_here', ['packages' => implode(', ', array_unique($stopped))]));
        }
    }
}
