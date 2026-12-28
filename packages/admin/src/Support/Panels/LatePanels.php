<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Panels;

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Capell\Admin\Support\AdminPanelEntrypoint;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Admin\Support\AdminSurfaceContributionRegistry;
use Capell\Admin\Support\ProvenanceRouteCollection;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Support\Install\ApplicationInstallation;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Closure;
use Filament\FilamentServiceProvider;
use Filament\PanelRegistry;
use Filament\Support\Commands\AssetsCommand;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\RouteListCommand;
use Illuminate\Queue\Worker;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Livewire\LivewireManager;
use Livewire\LivewireServiceProvider;
use ReflectionClass;
use Throwable;

/**
 * In a command, and in a web request with cached routes, the panels are made when something first asks for one or for a
 * route that may be theirs, instead of every time the application starts. Everything else a package registers is still
 * there from the start. What is made late is made as if the application were starting: the same steps in the same
 * order, each route in its usual place.
 *
 * Requests without cached routes or for the admin itself, Octane, tests, an application Capell is not installed in yet,
 * and Capell inside an application's own panel all make their panels at the start.
 */
final class LatePanels
{
    /** The one worker of this process. Its class is not bound, so only this name gives it. */
    private const string QUEUE_WORKER = 'queue.worker';

    /** The ways a web server runs PHP that start the application afresh for each request. */
    private const array ONE_REQUEST_SERVERS = ['fpm-fcgi', 'cgi-fcgi', 'apache2handler', 'litespeed', 'cli-server'];

    /** The panels are not made yet. */
    private bool $waiting = false;

    private bool $building = false;

    /** The panels are there, and what was left for that moment is running. */
    private bool $finishing = false;

    /** Filament's provider is starting, so its route file may ask for the panels. */
    private bool $filamentStarting = false;

    private bool $livewireStarting = false;

    private bool $packagesRegistered = false;

    private bool $registeringPackages = false;

    private ?Throwable $failure = null;

    /** @var list<Closure(): void> Steps of the panels themselves, for when they and their routes are there. */
    private array $afterwards = [];

    /** @var list<Closure(): void> Work of others that needs the panels but is not worth making them for. */
    private array $whenThere = [];

    private string $locale = '';

    public function __construct(private readonly Application $app) {}

    /** Called when every provider has registered and none has started. */
    public function arrange(): void
    {
        $filament = $this->app->getProvider(FilamentServiceProvider::class);
        if (! $filament instanceof FilamentServiceProvider || ! $this->mayWait()) {
            return;
        }

        $this->waiting = true;
        $this->locale = $this->app->getLocale();
        $this->app->instance(PanelRegistry::class, new LatePanelRegistry($this));

        $filament->booting(function (): void {
            $this->filamentStarting = true;
        });
        $filament->booted(function (): void {
            $this->filamentStarting = false;
            // With cached routes Filament's route file is not read, so nobody has asked yet.
            if ($this->waiting) {
                $this->registerPackages();
            }
        });

        $livewire = $this->app->getProvider(LivewireServiceProvider::class);
        $livewire?->booting(function (): void {
            $this->livewireStarting = true;
        });
        $livewire?->booted(function (): void {
            $this->livewireStarting = false;
        });

        // These two read what the panels leave behind without asking for a panel.
        foreach ([AssetsCommand::class, RouteListCommand::class] as $command) {
            $this->app->resolving($command, $this->build(...));
        }

        // A package that starts in a running command joins panels that are already there.
        $this->app->make(InstalledRuntimeLifecycle::class)->beforeLateActivation($this->build(...));

        // A panel gives its screens their Livewire names.
        $this->app->make(LivewireManager::class)->resolveMissingComponent(function (string $name): ?string {
            if (! $this->waiting || $this->building) {
                return null;
            }

            $this->build();
            $class = $this->app->make('livewire.finder')->resolveClassComponentClassName($name);

            return is_string($class) ? $class : null;
        });
    }

    public function isWaiting(): bool
    {
        return $this->waiting;
    }

    /** Whether the application has started, seen from the panels: while they are made late, it has not. */
    public function applicationHasStarted(): bool
    {
        return $this->app->isBooted() && ! $this->building;
    }

    /** Whether a web request, which has its cached routes already, has just made the panels. */
    public function isFinishingDuringRequest(): bool
    {
        return $this->finishing && ! $this->app->runningInConsole();
    }

    /**
     * Runs the callback once the application has started and the panels and their routes are there.
     *
     * @param  Closure(): void  $callback
     */
    public function whenStarted(Closure $callback): void
    {
        if ($this->building && $this->app->isBooted()) {
            $this->afterwards[] = $callback;

            return;
        }

        $this->app->booted($callback);
    }

    /**
     * Runs the callback now, or if the panels still wait, once something has made them.
     *
     * @param  Closure(): void  $callback
     */
    public function withPanels(Closure $callback): void
    {
        if ($this->waiting) {
            $this->whenThere[] = $callback;

            return;
        }

        $callback();
    }

    /** Whether it is Filament's route file that asks for the panels. If so, its place among the routes is kept. */
    public function leavesRoutesForLater(): bool
    {
        if (! $this->waiting || $this->building || ! $this->filamentStarting) {
            return false;
        }

        if ($this->packagesRegistered) {
            return true;
        }

        $this->registerPackages();
        $this->routes()?->holdPlace($this->buildForRoutes(...));

        return true;
    }

    /** Makes the panels now, unless they are there. */
    public function build(): void
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        // A package that asks while it registers has always been given the panels made so far, which is none.
        if (! $this->waiting || $this->building || $this->registeringPackages) {
            return;
        }

        $this->building = true;

        try {
            $this->asAtTheStart(function (): void {
                $registry = $this->app->make(PanelRegistry::class);
                // Making it anew runs what every panel provider left for this moment, the application's own included.
                $this->app->singleton(PanelRegistry::class, static fn (): PanelRegistry => $registry);
                $this->app->make(AdminSurfaceContributionRegistry::class)->fillPlace(function (): void {
                    $this->app->make(PanelRegistry::class);
                    $this->routes()?->fillPlace(static function (): void {
                        require dirname((string) new ReflectionClass(FilamentServiceProvider::class)->getFileName(), 2) . '/routes/web.php';
                    });
                });

                $this->waiting = false;
                $this->building = false;

                $afterwards = [...$this->afterwards, ...$this->whenThere];
                $this->afterwards = [];

                $this->whenThere = [];
                $this->finishing = true;
                foreach ($afterwards as $callback) {
                    $callback();
                }
            });
        } catch (Throwable $throwable) {
            // Half a list of panels must never pass for the whole one.
            $this->failure = $throwable;

            // Every later job of this worker would meet the same failure, so it stops after this one. The other workers
            // have panels of their own, and the worker that takes its place makes them afresh.
            $worker = $this->app->resolved(self::QUEUE_WORKER) ? $this->app->make(self::QUEUE_WORKER) : null;
            if ($worker instanceof Worker) {
                $worker->shouldQuit = true;
            }

            throw $throwable;
        } finally {
            $this->building = false;
            $this->finishing = false;
        }
    }

    /** Somebody reads the routes, and those of the panels are not among them yet. */
    private function buildForRoutes(): void
    {
        // Livewire looks for an update address of the application's before it adds its own, in every command. It
        // prefers the application's whenever it finds one, so one that a panel adds later still wins.
        if (! $this->livewireStarting) {
            $this->build();
        }
    }

    private function mayWait(): bool
    {
        return ($this->app->runningInConsole() || $this->isOneCachedRequest())
            && ! $this->app->runningUnitTests()
            && config('capell-admin.panel.build_in_every_command') !== true
            && ! $this->app->resolved(PanelRegistry::class)
            && $this->routes() instanceof ProvenanceRouteCollection
            && ! InstallMode::isEmbedded()
            && $this->app->make(ApplicationInstallation::class)->isInstalled()
            && CapellCore::getPackage(AdminServiceProvider::$packageName)->isInstalled();
    }

    /**
     * A web server's process that starts the application for one request, with cached routes. Without those the routes of
     * the panels are needed to find out who answers. A process that serves many requests makes the panels before the
     * first, and a request for the admin itself needs them anyway.
     */
    private function isOneCachedRequest(): bool
    {
        if (! in_array(PHP_SAPI, self::ONE_REQUEST_SERVERS, true) || ! $this->app->routesAreCached() || ! $this->app->bound('request')) {
            return false;
        }

        $path = AdminPanelEntrypoint::path();

        return $path !== '' && ! $this->app->make('request')->is($path, $path . '/*');
    }

    /** What the panel registers for the rest of the application, such as the policies and listeners of packages. */
    private function registerPackages(): void
    {
        if ($this->packagesRegistered) {
            return;
        }

        $this->packagesRegistered = true;
        $this->registeringPackages = true;

        try {
            // Screens stand in the order they are added in. Capell's own panel provider adds those of the admin first;
            // in a panel of the application the plugin starts the packages and finds their screens before them.
            if ($this->app->getProvider(AdminPanelProvider::class) instanceof AdminPanelProvider) {
                $this->app->make(AdminRuntimeActivator::class)->prepare();
            }

            $this->app->make(CapellAdminPlugin::class)->registerPackages();
            $this->app->make(AdminSurfaceContributionRegistry::class)
                ->holdPlace(fn () => $this->app->make(AdminRuntimeActivator::class)->prepare());
        } finally {
            $this->registeringPackages = false;
        }
    }

    private function routes(): ?ProvenanceRouteCollection
    {
        $routes = $this->app->make(Router::class)->getRoutes();

        return $routes instanceof ProvenanceRouteCollection ? $routes : null;
    }

    /**
     * A job may have changed the language, and a command such as `optimize` starts a second application, which then
     * answers for the first. Labels and wiring must come out as they would have at the start.
     *
     * @param  Closure(): void  $callback
     */
    private function asAtTheStart(Closure $callback): void
    {
        $container = Container::getInstance();
        $locale = $this->app->getLocale();
        $this->actAs($this->app, $container);
        if ($locale !== $this->locale) {
            $this->app->setLocale($this->locale);
        }

        try {
            $callback();
        } finally {
            if ($locale !== $this->locale) {
                $this->app->setLocale($locale);
            }

            $this->actAs($container, $this->app);
        }
    }

    private function actAs(Container $application, Container $current): void
    {
        if ($application === $current || ! $application instanceof Application) {
            return;
        }

        Container::setInstance($application);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($application);
    }
}
