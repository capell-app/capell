<?php

declare(strict_types=1);

namespace Capell\Core\Support\Packages;

use Capell\Core\Actions\RegisterBlazeOptimizedViewsAction;
use Capell\Core\Contracts\PackageServiceProvidable;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptContext;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\Install\ApplicationInstallation;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Closure;
use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Request;
use Livewire\Livewire;
use Override;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Spatie\LaravelPackageTools\PackageServiceProvider;

/**
 * @api
 */
abstract class AbstractPackageServiceProvider extends PackageServiceProvider implements PackageServiceProvidable
{
    use RegistersInstalledRuntime;

    public static string $name;

    public static string $packageName;

    public static PackageTypeEnum $type = PackageTypeEnum::Plugin;

    public static function getName(): string
    {
        return static::$name !== '' && static::$name !== '0' ? static::$name : throw new RuntimeException('Name not set');
    }

    public static function getType(): PackageTypeEnum
    {
        return static::$type;
    }

    #[Override]
    public function registeringPackage(): void
    {
        $this->app->singletonIf(CapellPackageRegistry::class);
        $this->registerPackageMetadata();
        $this->rememberManifestReceiptContexts();

        $usesInstalledRuntime = new ReflectionMethod($this, 'bootInstalledRuntime')->getDeclaringClass()->getName() !== self::class;

        $this->booted(function () use ($usesInstalledRuntime): void {
            if (! $this->app->make(ExtensionQuarantineGate::class)->allows($this->receiptOwnerPackage())) {
                return;
            }

            $receipts = $this->app->make(ExtensionContributionReceiptRegistry::class);
            $contexts = $receipts->providerContexts(static::class);
            if ($contexts === []) {
                $contexts[] = TrustedCorePackages::contains($this->receiptOwnerPackage())
                    ? ExtensionContributionReceiptContext::foundation($this->receiptOwnerPackage(), $this->receiptProviderBucket(), static::class)
                    : ExtensionContributionReceiptContext::forPackage($this->receiptOwnerPackage(), $this->receiptProviderBucket(), static::class);
            }

            $installation = $this->app->make(ApplicationInstallation::class);
            $installed = $installation->isInstalled();
            $bootInstalled = fn () => $this->bootWhenInstalled(function (): void {
                $this->bootInstalledPackage();
            });

            $receipts->withContexts($contexts, function () use ($usesInstalledRuntime, $installed, $bootInstalled): void {
                $this->bootPackage();

                if (! $usesInstalledRuntime && $installed) {
                    $bootInstalled();
                }
            });

            if (! $usesInstalledRuntime && ! $installed) {
                $installation->whenInstalled(static fn () => $receipts->withContexts($contexts, $bootInstalled));
            }
        });

        if ($usesInstalledRuntime) {
            $this->registerInstalledRuntime($this->receiptOwnerPackage(), $this->receiptProviderBucket());
        }
    }

    /**
     * Boot work required before installation or during package discovery.
     *
     * New installed runtime wiring belongs in bootInstalledRuntime().
     */
    protected function bootPackage(): self
    {
        return $this;
    }

    /**
     * Opt-in, once-per-bootstrap wiring. Overrides replace the legacy installed
     * callback; packageBooted() and bootPackage() retain their existing semantics.
     */
    protected function bootInstalledRuntime(): void {}

    protected function bootInstalledPackage(): self
    {
        return $this;
    }

    protected function bootWhenInstalled(callable $callback): void
    {
        if ($this->isDiscoveringPackages() || ! $this->isPackageInstalled()) {
            return;
        }

        $callback();
    }

    protected function isDiscoveringPackages(): bool
    {
        // Only a console process has a running command.
        if (! $this->app->runningInConsole()) {
            return false;
        }

        $arguments = Request::server('argv') ?? [];

        return is_array($arguments) && in_array('package:discover', $arguments, true);
    }

    protected function isPackageInstalled(): bool
    {
        return CapellCore::getPackage(static::$packageName)->isInstalled();
    }

    protected function isLivewireV3(): bool
    {
        $version = InstalledVersions::getVersion('livewire/livewire');

        return $version !== null && version_compare($version, '4.0.0', '<');
    }

    /** @return class-string|null */
    protected function packageSettingClass(): ?string
    {
        return null;
    }

    protected function packageSetupCommand(): ?string
    {
        return null;
    }

    /** @return array<int, string> */
    protected function packageSetupParameters(): array
    {
        return [];
    }

    protected function registerAboutInfo(?string $packageName = null): static
    {
        if ($this->app->runningInConsole()) {
            AboutCommand::add('Capell', [
                static::$name => fn (): ?string => CapellCore::getInstalledPrettyVersion($packageName ?? static::$packageName),
            ]);
        }

        return $this;
    }

    protected function registerPackageMetadata(): static
    {
        $providerFile = new ReflectionClass(static::class)->getFileName();

        throw_if($providerFile === false, RuntimeException::class, 'Package service provider file not found');

        CapellCore::registerPackage(
            static::$packageName,
            type: static::getType(),
            serviceProviderClass: static::class,
            path: $this->resolvePackagePath($providerFile),
            version: CapellCore::getInstalledPrettyVersion(static::$packageName) ?? 'dev',
            setting: $this->packageSettingClass(),
            setupCommand: $this->packageSetupCommand(),
            setupParams: $this->packageSetupParameters(),
        );

        return $this;
    }

    /** @param array<int, string> $viewPaths */
    protected function registerBlazeOptimizedViews(array $viewPaths): static
    {
        foreach ($viewPaths as $viewPath) {
            RegisterBlazeOptimizedViewsAction::run($viewPath);
        }

        return $this;
    }

    /**
     * @param  array<string, class-string>  $components
     * @param  array<string, string>|null  $namespace
     */
    protected function registerLivewireComponentDefinitions(array $components, ?array $namespace = null): static
    {
        if (! $this->app->bound('livewire.finder')) {
            return $this;
        }

        foreach ($components as $name => $component) {
            Livewire::component($name, $component);
        }

        if ($namespace !== null && $this->isLivewireV3() === false) {
            Livewire::addNamespace(...$namespace);
        }

        return $this;
    }

    /**
     * Canonical entry point for contributing core surfaces (page types,
     * components, models, interceptors, subscribers, settings). Prefer this
     * over the CapellCore facade and raw container tags.
     */
    protected function surface(): PackageSurfaceRegistrar
    {
        return $this->app->make(PackageSurfaceRegistrar::class);
    }

    /** @param Closure(Schedule): void $callback */
    protected function registerSchedule(Closure $callback): static
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) use ($callback): void {
            if ($this->app->make(ApplicationInstallation::class)->isInstalled()) {
                $callback($schedule);
            }
        });

        return $this;
    }

    /** An application that has only required Capell keeps its own routes, its "not found" page included. */
    #[Override]
    protected function bootPackageRoutes(): self
    {
        $this->app->make(ApplicationInstallation::class)->whenInstalled(function (): void {
            parent::bootPackageRoutes();
        });

        return $this;
    }

    private function resolvePackagePath(string $providerFile): string
    {
        if (InstalledVersions::isInstalled(static::$packageName)) {
            $installPath = InstalledVersions::getInstallPath(static::$packageName);

            if (is_string($installPath) && $installPath !== '') {
                return realpath($installPath) ?: $installPath;
            }
        }

        $directory = dirname($providerFile);

        while ($directory !== dirname($directory)) {
            if (is_file($directory . '/composer.json')) {
                return realpath($directory) ?: $directory;
            }

            $directory = dirname($directory);
        }

        throw new RuntimeException('Package root could not be resolved for ' . static::$packageName);
    }

    // Direct Laravel provider registration also needs provenance before app-booting callbacks.
    private function rememberManifestReceiptContexts(): void
    {
        $manifest = $this->app->make(CapellPackageRegistry::class)->get($this->receiptOwnerPackage());
        $namespace = $manifest?->resolvedNamespace();
        if ($manifest === null || $namespace === null) {
            return;
        }

        $receipts = $this->app->make(ExtensionContributionReceiptRegistry::class);
        $activeContexts = $receipts->activeContexts();
        if ($activeContexts !== []) {
            foreach ($activeContexts as $context) {
                if ($context->ownerPackage === $manifest->name && $context->sourceClass === static::class) {
                    $receipts->rememberProviderContext(static::class, $context);
                    $receipts->rememberNamespaceContext($namespace, $context);
                }
            }

            return;
        }

        $role = RuntimeRoleResolver::boundTo($this->app)->role();
        foreach ($manifest->providers->toArray() as $bucket => $providers) {
            if (! $role->loadsAuthoringProviders() && in_array($bucket, ['install', 'admin'], true)) {
                continue;
            }

            if (! in_array(static::class, $providers, true)) {
                continue;
            }

            $context = TrustedCorePackages::contains($manifest->name)
                ? ExtensionContributionReceiptContext::foundation($manifest->name, $bucket, static::class)
                : ExtensionContributionReceiptContext::forPackage($manifest->name, $bucket, static::class);
            $receipts->rememberProviderContext(static::class, $context);
            $receipts->rememberNamespaceContext($namespace, $context);
        }
    }

    private function receiptOwnerPackage(): string
    {
        return static::$packageName === 'capell-app/capell' ? 'capell-app/core' : static::$packageName;
    }

    private function receiptProviderBucket(): string
    {
        return match ($this->receiptOwnerPackage()) {
            'capell-app/core' => 'runtime',
            'capell-app/admin' => 'admin',
            'capell-app/frontend' => 'frontend',
            'capell-app/marketplace' => 'admin',
            default => 'runtime',
        };
    }
}
