<?php

declare(strict_types=1);

namespace Capell\Core\Support\Packages;

use Capell\Core\Actions\Install\RegisterProviderCommandsInCurrentProcessAction;
use Capell\Core\Actions\Packages\FindUnmetPackageRequirementsAction;
use Capell\Core\Events\InstalledRuntimeRefreshed;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Http\Middleware\EnsureInstalledRuntimeAvailable;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptContext;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\Routing\RoutesSoFar;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use RuntimeException;
use Throwable;
use WeakMap;
use WeakReference;

/** Application-bootstrap state: never reset this service at request/job boundaries. */
final class InstalledRuntimeLifecycle
{
    /** @var array<class-string, array{package: string, bucket: string, activate: Closure(): void}> */
    private array $providers = [];

    /** @var array<class-string, 'activating'|'active'|'failed'> */
    private array $states = [];

    /** @var array<string, list<Route>> */
    private array $packageRoutes = [];

    private bool $refreshing = false;

    private bool $unavailable = false;

    /** @var array<string, array{package: string, provider: string, bucket: string, step: string, panel: ?string, message: string}> */
    private array $failures = [];

    private bool $bootRefreshScheduled = false;

    private bool $installerHasInstalled = false;

    /** @var array<class-string, true> */
    private array $bootedProviders = [];

    private int $registrationDepth = 0;

    /** @var array<string, array<class-string, true>> */
    private array $pending = [];

    /** @var WeakReference<Throwable>|null */
    private ?WeakReference $lastFailure = null;

    /** @var WeakReference<RuntimeException>|null */
    private ?WeakReference $partialProviders = null;

    /** @var array<string, true> */
    private array $activatedPackages = [];

    /** @var array<string, array<string, true>> */
    private array $requirementSkips = [];

    /** @var WeakMap<Throwable, true> */
    private WeakMap $reported;

    /** @var list<Closure(): void> */
    private array $beforeLateActivation = [];

    private bool $startingUp = false;

    /** What waits for a late activation is being made ready, and may refresh the packages itself. */
    private bool $announcing = false;

    public function __construct(private readonly Application $app)
    {
        $this->reported = new WeakMap;
    }

    /** @param class-string $provider */
    public static function adopts(string $provider): bool
    {
        return in_array(RegistersInstalledRuntime::class, class_uses_recursive($provider), true)
            && new ReflectionMethod($provider, 'bootInstalledRuntime')->getDeclaringClass()->getName() !== AbstractPackageServiceProvider::class;
    }

    public function wasReported(Throwable $exception): bool
    {
        return isset($this->reported[$exception]);
    }

    /**
     * Activation hooks register routes independently of any enclosing route group.
     *
     * @param  class-string  $provider
     * @param  Closure(): void  $activate
     */
    public function register(string $provider, string $package, string $bucket, Closure $activate): void
    {
        if (isset($this->providers[$provider])) {
            return;
        }

        $this->providers[$provider] = ['package' => $package, 'bucket' => $bucket, 'activate' => $activate];
        $this->pending[$package][$provider] = true;
    }

    public function assertCanActivate(?string $package = null): void
    {
        if (Container::getInstance() !== $this->app) {
            throw new RuntimeException(__('capell-core::runtime-refresh.owning_application_required'));
        }

        if ($package !== null) {
            $this->assertPackageAvailable($package);
        } elseif ($this->unavailable) {
            throw new RuntimeException(__('capell-core::runtime-refresh.failed_application'));
        }
    }

    public function recordFailure(Throwable $exception, string $package, string $provider, string $bucket, string $step, ?string $panel = null): void
    {
        $reported = $this->wasReported($exception);
        $this->reported[$exception] = true;
        $key = $panel === null ? $package : 'panel:' . $panel;
        if (isset($this->failures[$key])) {
            return;
        }

        $this->failures[$key] = ['package' => $package, 'provider' => $provider, 'bucket' => $bucket, 'step' => $step, 'panel' => $panel, 'message' => $exception->getMessage()];
        if (! $reported) {
            Log::error('Installed runtime registration failed.', [...$this->failures[$key], 'exception' => (string) $exception]);
        }
    }

    /** @return list<array{package: string, provider: string, bucket: string, step: string, panel: ?string, message: string}> */
    public function failures(): array
    {
        return array_values($this->failures);
    }

    public function packageFailed(string $package): bool
    {
        return isset($this->failures[$package]);
    }

    /** Bootstrap failures deny protected surfaces, never the application's entry points. */
    public function refreshForBootstrap(?string $package = null): void
    {
        // Work done just before a late activation refreshes too, and what it turns on was not on at the start.
        $this->startingUp = $package === null && ! $this->announcing;
        try {
            $this->refresh($package);
        } catch (Throwable $throwable) {
            // Once the application has booted, a test setup that loaded only some of a package's
            // providers fails where it is set up. A provider registered later refreshes only its
            // own package, and the rest of that package may still be on the way, so it stays quiet
            // until an explicit refresh.
            throw_if($package === null && $this->partialProviders?->get() === $throwable, $throwable);
            throw_if(! $this->failed($throwable) && ! $this->unavailable, $throwable);
        } finally {
            $this->startingUp = false;
        }
    }

    /** The installer has installed its first package, so the installed records describe this site from here on. */
    public function installerHasInstalled(): void
    {
        $this->installerHasInstalled = true;
    }

    /** Whether this process is capell:install, and not one that called it and goes on with work of its own. */
    public function isTheInstallerItself(): bool
    {
        return $this->running('capell:install');
    }

    public function invalidate(): void
    {
        $this->unavailable = true;
    }

    public function isUnavailable(): bool
    {
        return $this->unavailable;
    }

    /** @param class-string $provider */
    public function providerBooted(string $provider): void
    {
        if (isset($this->bootedProviders[$provider])) {
            return;
        }

        $this->bootedProviders[$provider] = true;
        if ($this->app->isBooted()) {
            $this->refreshForBootstrap($this->providers[$provider]['package']);

            return;
        }

        if (! $this->bootRefreshScheduled) {
            $this->bootRefreshScheduled = true;
            $this->app->booted(function (): void {
                $this->refreshForBootstrap();
            });
        }
    }

    /** Makes what the application left for later, such as the admin panels, while its own code is still what is on disk. */
    public function completeWhatWaits(): void
    {
        // The packages the application started with are activated as its start ends, which is not late.
        if ($this->startingUp || $this->announcing || ! $this->app->isBooted()) {
            return;
        }

        $this->announcing = true;

        try {
            foreach ($this->beforeLateActivation as $callback) {
                $callback();
            }
        } finally {
            $this->announcing = false;
        }
    }

    /**
     * Runs the callback before a package starts in an application that has already started.
     *
     * @param  Closure(): void  $callback
     */
    public function beforeLateActivation(Closure $callback): void
    {
        $this->beforeLateActivation[] = $callback;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function duringProviderRegistration(Closure $callback, ?string $package = null): mixed
    {
        $this->completeWhatWaits();
        $this->registrationDepth++;
        try {
            $result = $callback();
        } finally {
            $this->registrationDepth--;
        }

        if ($this->app->isBooted()) {
            $this->refresh($package);
        }

        return $result;
    }

    public function refresh(?string $package = null): void
    {
        if ($this->refreshing || $this->registrationDepth > 0 || $this->discovering()) {
            return;
        }

        if ($this->unavailable && $package === null) {
            throw new RuntimeException(__('capell-core::runtime-refresh.failed_application'));
        }

        if ($this->pending === [] && $this->activatedPackages === []) {
            return;
        }

        $this->assertCanActivate($package);
        $this->completeWhatWaits();
        $this->refreshing = true;

        try {
            $this->app->make(PackageSurfaceRegistrar::class)->duringPackageInstallation(function (): void {
                $failure = null;
                do {
                    $known = count($this->providers);
                    $completed = [];
                    foreach (array_keys($this->pending) as $package) {
                        try {
                            $this->activatePackage($package, [], $completed);
                        } catch (Throwable $exception) {
                            $failure ??= $exception;
                        }
                    }
                } while (count($this->providers) !== $known);

                $activated = array_keys($this->activatedPackages);
                foreach ($activated as $package) {
                    if ($this->app->isBooted()) {
                        $this->app->make(Dispatcher::class)->dispatch(new InstalledRuntimeRefreshed(CapellCore::getPackage($package), $this->startingUp));
                    }

                    unset($this->activatedPackages[$package]);
                }

                if (! $failure instanceof Throwable) {
                    return;
                }

                throw $failure;
            });
        } catch (Throwable $throwable) {
            // Preserve identity for the loader without retaining a failed job's trace.
            $this->lastFailure = WeakReference::create($throwable);

            throw $throwable;
        } finally {
            $this->refreshing = false;
        }
    }

    public function failed(Throwable $throwable): bool
    {
        return $this->lastFailure?->get() === $throwable;
    }

    /** @param list<string> $checked */
    private function assertPackageAvailable(string $package, array $checked = []): void
    {
        if ($this->packageFailed($package)) {
            throw new RuntimeException(__('capell-core::runtime-refresh.failed_application'));
        }

        if (in_array($package, $checked, true) || ! CapellCore::hasPackage($package)) {
            return;
        }

        $data = CapellCore::getPackage($package);
        if ($data->getKind() === 'bundle') {
            foreach ($data->getRequirements() as $member) {
                $this->assertPackageAvailable($member, [...$checked, $package]);
            }
        }
    }

    /**
     * @param  list<string>  $ancestors
     * @param  array<string, bool>  $completed
     */
    private function activatePackage(string $package, array $ancestors, array &$completed): bool
    {
        if (array_key_exists($package, $completed)) {
            return $completed[$package];
        }

        if (! CapellCore::isPackageEnabled($package) || $this->waitsForInstaller($package)) {
            return $completed[$package] = false;
        }

        if (! $this->app->make(ExtensionQuarantineGate::class)->allows($package)) {
            return $completed[$package] = false;
        }

        if (in_array($package, $ancestors, true)) {
            throw new RuntimeException('Circular installed-runtime dependency: ' . implode(' -> ', [...$ancestors, $package]));
        }

        $data = CapellCore::getPackage($package);
        $unmet = FindUnmetPackageRequirementsAction::run($data);
        if ($unmet !== []) {
            foreach ($unmet as $requirement) {
                $this->recordRequirementSkip($requirement->package, $requirement->requirement);
            }

            return $completed[$package] = false;
        }

        unset($this->requirementSkips[$package]);

        // Composer discovery can preload a main provider absent from every bucket.
        $main = $data->serviceProviderClass;
        if ($ancestors !== [] && $main !== null && self::adopts($main) && ! isset($this->providers[$main])) {
            return $completed[$package] = false;
        }

        $loaded = [];
        $missing = [];
        foreach (['auth', 'runtime', 'admin', 'frontend'] as $bucket) {
            if (! $this->selected($bucket)) {
                continue;
            }

            foreach ($data->getProviderClasses($bucket) as $provider) {
                if (isset($this->providers[$provider]) || $this->app->providerIsLoaded($provider)) {
                    $loaded[$provider] = true;
                } else {
                    $missing[$provider] = true;
                }
            }
        }

        if ($missing !== []) {
            // A package that ships several providers stays switched off until all of them load. In
            // production that is a package this process does not run; in a test it is a setup that
            // named only some of them, which would otherwise surface far away as missing surfaces.
            if ($loaded !== [] && $this->app->runningUnitTests()) {
                $exception = new RuntimeException(sprintf(
                    'Installed package [%s] has only some of its providers loaded, so it cannot activate. Also load: %s.',
                    $package,
                    implode(', ', array_keys($missing)),
                ));
                $this->partialProviders = WeakReference::create($exception);

                throw $exception;
            }

            return $completed[$package] = false;
        }

        foreach ($data->getRequirements() as $requirement) {
            // The foundation runs whenever Capell runs, under either Composer name: a host
            // installed from capell-app/capell has no capell-app/core package to activate.
            if (TrustedCorePackages::isCoreRuntimePackage($requirement)) {
                continue;
            }

            if (! $this->activatePackage($requirement, [...$ancestors, $package], $completed)) {
                return $completed[$package] = false;
            }
        }

        do {
            $known = count($this->providers);
            foreach (array_keys($this->pending[$package] ?? []) as $provider) {
                $registration = $this->providers[$provider];

                if (in_array($this->states[$provider] ?? null, ['activating', 'active'], true)) {
                    continue;
                }

                if (! $this->selected($registration['bucket'])) {
                    continue;
                }

                $this->states[$provider] = 'activating';
                $router = $this->app->make(Router::class);
                $routes = $router->getRoutes();
                $before = array_map(spl_object_id(...), RoutesSoFar::of($routes));

                try {
                    $receipts = $this->app->make(ExtensionContributionReceiptRegistry::class);
                    $context = TrustedCorePackages::contains($package)
                        ? ExtensionContributionReceiptContext::foundation($package, $registration['bucket'], $provider)
                        : ExtensionContributionReceiptContext::forPackage($package, $registration['bucket'], $provider);
                    $receipts->withContexts([$context], static function () use ($router, $registration): void {
                        RegisterProviderCommandsInCurrentProcessAction::run(function () use ($router, $registration): void {
                            RouteGroupIsolation::run($router, $registration['activate']);
                        });
                    });
                    $this->states[$provider] = 'active';
                    unset($this->pending[$package][$provider]);
                    if ($this->pending[$package] === []) {
                        unset($this->pending[$package]);
                    }

                    $this->activatedPackages[$package] = true;
                } catch (Throwable $throwable) {
                    // An opaque hook cannot roll back partially registered wiring.
                    $this->states[$provider] = 'failed';
                    $this->unavailable = true;
                    $this->recordFailure($throwable, $package, $provider, $registration['bucket'], 'installed-runtime-hook');

                    throw $throwable;
                } finally {
                    foreach (RoutesSoFar::of($routes) as $route) {
                        if (! in_array(spl_object_id($route), $before, true)) {
                            $this->packageRoutes[$package][] = $route;
                        }
                    }

                    if ($this->packageFailed($package)) {
                        foreach ($this->packageRoutes[$package] ?? [] as $route) {
                            $route->middleware(EnsureInstalledRuntimeAvailable::class . ':' . $package);
                            $route->computedMiddleware = null;
                        }
                    }
                }
            }
        } while (count($this->providers) !== $known);

        return $completed[$package] = true;
    }

    private function recordRequirementSkip(string $package, string $requirement): void
    {
        if (isset($this->requirementSkips[$package][$requirement])) {
            return;
        }

        $this->requirementSkips[$package][$requirement] = true;
        $context = ['package' => $package, 'requirement' => $requirement];
        Log::warning(__('capell-core::package-requirements.runtime_skipped', $context), $context);
    }

    private function selected(string $bucket): bool
    {
        return in_array($bucket, ['runtime', 'auth', 'frontend'], true)
            || ($bucket === 'admin' && $this->app->make(RuntimeRoleResolver::class)->role()->loadsAuthoringProviders());
    }

    /**
     * Installing over a finished site empties its database. An extension that was on would keep listening in this
     * process and ask for tables that come back later, or never when it was not chosen again. So the installer starts
     * with extensions off, as on a new site, and each is switched on once it is installed.
     */
    private function waitsForInstaller(string $package): bool
    {
        return ! $this->installerHasInstalled
            && ! TrustedCorePackages::contains($package)
            && $this->isTheInstallerItself();
    }

    private function discovering(): bool
    {
        return $this->running('package:discover');
    }

    /** Only a console process has a running command. */
    private function running(string $command): bool
    {
        if (! $this->app->runningInConsole()) {
            return false;
        }

        $arguments = $this->app->make('request')->server('argv', []);

        return is_array($arguments) && in_array($command, $arguments, true);
    }
}
