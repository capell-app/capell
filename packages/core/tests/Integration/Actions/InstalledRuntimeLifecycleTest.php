<?php

declare(strict_types=1);

use Capell\Core\Actions\DisablePackageAction;
use Capell\Core\Actions\EnablePackageAction;
use Capell\Core\Actions\Install\RegisterProviderCommandsInCurrentProcessAction;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Actions\Packages\FindUnmetPackageRequirementsAction;
use Capell\Core\Actions\RuntimeRefresh\RefreshInstalledPackageRuntimeAction;
use Capell\Core\Actions\UninstallPackageAction;
use Capell\Core\Data\Runtime\RuntimeRoleSelectionData;
use Capell\Core\Events\InstalledRuntimeRefreshed;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Octane\FlushResettableState;
use Capell\Core\Support\Diagnostics\Checks\InstalledRuntimeCheck;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Core\Support\PackageRegistry\CapellPackageLoader;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Capell\Core\Tests\Support\BootCallbackRuntimeFixture;
use Capell\Core\Tests\Support\ComposerDependencyRuntimeFixture;
use Capell\Core\Tests\Support\ComposerDependentRuntimeFixture;
use Capell\Core\Tests\Support\FailingBundleRuntimeFixture;
use Capell\Core\Tests\Support\Fixtures\Autoload\InstallSupportActionReporter;
use Capell\Core\Tests\Support\LegacyEnableRuntimeFixture;
use Capell\Core\Tests\Support\LoaderDependencyRuntimeFixture;
use Capell\Core\Tests\Support\LoaderDependentRuntimeFixture;
use Capell\Core\Tests\Support\OrdinaryRuntimeChildFixture;
use Capell\Core\Tests\Support\RuntimeLifecycleFixture;
use Capell\Core\Tests\Support\SandboxInstallRuntimeFixture;
use Capell\Core\Tests\Support\UnloadedLegacyRuntimeFixture;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    CapellCore::registerPackage(RuntimeLifecycleFixture::$packageName, serviceProviderClass: RuntimeLifecycleFixture::class);
    CapellCore::forcePackageInstalled(RuntimeLifecycleFixture::$packageName, false);
});

it('activates an unguarded installed phase exactly once after installation and repeated refresh', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    expect($provider->registrations)->toBe([]);

    InstallPackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName));
    $provider->callBootedCallbacks();
    $provider->callBootedCallbacks();

    expect($provider->registrations)->toBe(['runtime'])
        ->and(app()->getProvider(RuntimeLifecycleFixture::class))->toBe($provider);
});

it('does not build its helpers through the container for each extension it switches on', function (): void {
    // Boot does this for every provider of every extension, and each build costs time on every request.
    $built = [];
    foreach ([RegisterProviderCommandsInCurrentProcessAction::class, FindUnmetPackageRequirementsAction::class] as $helper) {
        app()->beforeResolving($helper, function () use (&$built, $helper): void {
            $built[] = $helper;
        });
    }

    $provider = app()->register(RuntimeLifecycleFixture::class);
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    resolve(InstalledRuntimeLifecycle::class)->refresh();

    expect($provider->registrations)->toBe(['runtime'])
        ->and($built)->toBe([]);
});

it('recovers a runtime phase skipped by an application boot callback', function (): void {
    CapellCore::registerPackage(BootCallbackRuntimeFixture::$packageName, serviceProviderClass: BootCallbackRuntimeFixture::class);
    CapellCore::forcePackageInstalled(BootCallbackRuntimeFixture::$packageName, false);
    $provider = app()->register(BootCallbackRuntimeFixture::class);
    expect($provider->registrations)->toBe([]);

    InstallPackageAction::run(CapellCore::getPackage(BootCallbackRuntimeFixture::$packageName));

    expect($provider->registrations)->toBe(['runtime']);
});

it('signals retained queue workers after each completed lifecycle transition', function (string $transition): void {
    $package = CapellCore::getPackage(RuntimeLifecycleFixture::$packageName);
    if ($transition === 'uninstall') {
        CapellCore::markPackageInstalled($package->name);
    }

    Cache::forget('illuminate:queue:restart');

    match ($transition) {
        'install' => InstallPackageAction::run($package),
        'enable' => EnablePackageAction::run($package),
        'disable' => DisablePackageAction::run($package),
        'uninstall' => UninstallPackageAction::run($package),
        default => throw new LogicException('Unknown lifecycle transition.'),
    };

    expect(Cache::get('illuminate:queue:restart'))->toBeInt();
})->with(['install', 'enable', 'disable', 'uninstall']);

it('requires a fresh application after an activation failure', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    $provider->fail = true;
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);

    expect(fn () => resolve(InstalledRuntimeLifecycle::class)->refresh())->toThrow(RuntimeException::class, 'fixture failure');
    $provider->fail = false;
    expect(fn () => resolve(InstalledRuntimeLifecycle::class)->refresh())->toThrow(RuntimeException::class, 'fresh application');
    expect($provider->registrations)->toBe([]);
});

it('surfaces activation failures belonging to another provider during package loading', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    $provider->fail = true;
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: BootCallbackRuntimeFixture::$packageName,
        providers: ['runtime' => [BootCallbackRuntimeFixture::class]],
    ));
    CapellCore::registerManifestPackage($manifest, '1.0.0');
    CapellCore::markPackageInstalled($manifest->name);
    $registry = new CapellPackageRegistry;
    $registry->register($manifest);

    expect(fn (): array => new CapellPackageLoader(app(), $registry)->loadProviders())
        ->toThrow(RuntimeException::class, 'fixture failure');
});

it('does not retain a failed activation exception across later jobs', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    $provider->fail = true;
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $failure = null;

    try {
        resolve(InstalledRuntimeLifecycle::class)->refresh();
    } catch (RuntimeException $runtimeException) {
        $failure = WeakReference::create($runtimeException);
    }

    unset($runtimeException);

    expect($failure)->toBeInstanceOf(WeakReference::class)
        ->and($failure?->get())->toBeNull();
});

it('does not activate disabled failed or quarantined packages', function (string $state): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    match ($state) {
        'disabled' => CapellCore::markPackageDisabled(RuntimeLifecycleFixture::$packageName),
        'failed' => CapellCore::markPackageFailed(RuntimeLifecycleFixture::$packageName, 'fixture failure'),
        'quarantined' => CapellCore::markPackageProviderQuarantined(RuntimeLifecycleFixture::$packageName, RuntimeLifecycleFixture::class, 'fixture failure'),
        default => throw new LogicException('Unknown lifecycle state.'),
    };
    resolve(InstalledRuntimeLifecycle::class)->refresh();
    expect($provider->registrations)->toBe([]);
})->with(['disabled', 'failed', 'quarantined']);

it('retains successful activation across disable and re-enable in the same application', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    InstallPackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName));
    DisablePackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName));
    resolve(InstalledRuntimeLifecycle::class)->refresh();
    EnablePackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName));
    expect($provider->registrations)->toBe(['runtime']);
});

it('preserves legacy callback counts when enabling an already loaded provider', function (): void {
    CapellCore::registerPackage(LegacyEnableRuntimeFixture::$packageName, serviceProviderClass: LegacyEnableRuntimeFixture::class);
    CapellCore::markPackageInstalled(LegacyEnableRuntimeFixture::$packageName);
    $provider = app()->register(LegacyEnableRuntimeFixture::class);
    expect($provider->calls)->toBe(1);

    DisablePackageAction::run(CapellCore::getPackage(LegacyEnableRuntimeFixture::$packageName));
    EnablePackageAction::run(CapellCore::getPackage(LegacyEnableRuntimeFixture::$packageName));

    expect($provider->calls)->toBe(1);
});

it('orders required package activation before a dependent registered earlier', function (): void {
    CapellCore::registerPackage('test/dependency');
    CapellCore::getPackage(RuntimeLifecycleFixture::$packageName)->requirements = ['test/dependency'];
    $order = [];
    $runtime = resolve(InstalledRuntimeLifecycle::class);
    $runtime->register(RuntimeLifecycleFixture::class, RuntimeLifecycleFixture::$packageName, 'runtime', function () use (&$order): void {
        $order[] = 'dependent';
    });
    $runtime->register(BootCallbackRuntimeFixture::class, 'test/dependency', 'runtime', function () use (&$order): void {
        $order[] = 'dependency';
    });
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $runtime->refresh();
    expect($order)->toBe([]);
    CapellCore::markPackageInstalled('test/dependency');
    $runtime->refresh();
    $runtime->refresh();

    expect($order)->toBe(['dependency', 'dependent']);
});

it('activates a package whose requirements name a foundation package the registry does not report', function (string $foundationName): void {
    // A host installed from capell-app/capell registers the foundation under that name only,
    // so a manifest requiring capell-app/core finds no installed package of that name (and the
    // reverse for a split install). The foundation runs whenever Capell runs.
    CapellCore::clearPackages();
    CapellCore::registerPackage(RuntimeLifecycleFixture::$packageName, serviceProviderClass: RuntimeLifecycleFixture::class);
    CapellCore::forcePackageInstalled(RuntimeLifecycleFixture::$packageName, false);
    expect(CapellCore::hasPackage($foundationName))->toBeFalse();

    CapellCore::registerPackage('test/dependency');
    CapellCore::getPackage('test/dependency')->requirements = [$foundationName];
    CapellCore::markPackageInstalled('test/dependency');
    CapellCore::getPackage(RuntimeLifecycleFixture::$packageName)->requirements = ['test/dependency'];
    $provider = app()->register(RuntimeLifecycleFixture::class);

    InstallPackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName));

    expect($provider->registrations)->toBe(['runtime']);
})->with(['capell-app/core', 'capell-app/capell']);

it('reports every disabled requirement that prevents installed runtime activation and recovers after enable', function (): void {
    $logger = Log::spy();
    foreach (['test/disabled-dependency', 'test/other-disabled-dependency'] as $dependency) {
        CapellCore::registerPackage($dependency);
        CapellCore::markPackageInstalled($dependency);
        CapellCore::markPackageDisabled($dependency);
    }

    CapellCore::getPackage(RuntimeLifecycleFixture::$packageName)->requirements = ['test/disabled-dependency', 'test/other-disabled-dependency'];
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $provider = app()->register(RuntimeLifecycleFixture::class);
    $runtime = resolve(InstalledRuntimeLifecycle::class);
    $runtime->refresh();

    $check = resolve(InstalledRuntimeCheck::class)->check();
    expect($provider->registrations)->toBe([])
        ->and($check->passed)->toBeFalse()
        ->and($check->message)->toContain(RuntimeLifecycleFixture::$packageName, 'test/disabled-dependency', 'test/other-disabled-dependency');

    $logger->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, RuntimeLifecycleFixture::$packageName)
        && str_contains($message, 'test/disabled-dependency')
        && $context['requirement'] === 'test/disabled-dependency');

    CapellCore::markPackageInstalled('test/disabled-dependency');
    CapellCore::markPackageInstalled('test/other-disabled-dependency');
    $runtime->refresh();
    expect($provider->registrations)->toBe(['runtime'])
        ->and(resolve(InstalledRuntimeCheck::class)->check()->passed)->toBeTrue();
});

it('does not reset the activation guard at a request or sandbox boundary', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    InstallPackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName));
    resolve(FlushResettableState::class)->handle();
    $sandbox = clone app();
    $sandbox->make(InstalledRuntimeLifecycle::class)->refresh();
    expect($provider->registrations)->toBe(['runtime']);
});

it('refreshes a preloaded ordinary child provider after installation', function (): void {
    $child = app()->register(OrdinaryRuntimeChildFixture::class);
    expect($child->calls)->toBe(0);
    InstallPackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName));
    resolve(InstalledRuntimeLifecycle::class)->refresh();
    expect($child->calls)->toBe(1)->and(app()->getProvider(OrdinaryRuntimeChildFixture::class))->toBe($child);
});

it('refuses to activate inherited providers against another application sandbox', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $original = app();
    $sandbox = clone $original;
    Container::setInstance($sandbox);

    try {
        expect(fn () => $sandbox->make(InstalledRuntimeLifecycle::class)->refresh())
            ->toThrow(RuntimeException::class, 'owning application');
        expect($provider->registrations)->toBe([]);
    } finally {
        Container::setInstance($original);
    }

    $original->make(InstalledRuntimeLifecycle::class)->refresh();
    expect($provider->registrations)->toBe(['runtime']);
});

it('keeps public runtime refresh out of the admin bucket even for a preloaded child', function (bool $preloaded): void {
    $package = CapellCore::getPackage(RuntimeLifecycleFixture::$packageName);
    $package->manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: $package->name,
        providers: ['admin' => [OrdinaryRuntimeChildFixture::class]],
    ));
    app()->instance(RuntimeRoleResolver::class, new RuntimeRoleResolver(
        RuntimeRoleSelectionData::fromConfiguredValue('public'),
    ));
    $child = $preloaded ? app()->register(OrdinaryRuntimeChildFixture::class) : null;
    InstallPackageAction::run($package);
    resolve(InstalledRuntimeLifecycle::class)->refresh();
    expect(app()->providerIsLoaded(OrdinaryRuntimeChildFixture::class))->toBe($preloaded)
        ->and($child instanceof OrdinaryRuntimeChildFixture ? $child->calls : 0)->toBe(0);
})->with([false, true]);

it('does not activate installed runtime during package discovery', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $previous = request()->server('argv');
    request()->server->set('argv', ['artisan', 'package:discover']);
    try {
        resolve(InstalledRuntimeLifecycle::class)->refresh();
        expect($provider->registrations)->toBe([]);
    } finally {
        request()->server->set('argv', $previous);
    }

    resolve(InstalledRuntimeLifecycle::class)->refresh();
    expect($provider->registrations)->toBe(['runtime']);
});

it('reads the running command only in a console process', function (string $command): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $previous = request()->server('argv');
    $console = new ReflectionProperty(app(), 'isRunningInConsole');
    $before = $console->getValue(app());
    request()->server->set('argv', [$command]);
    $console->setValue(app(), false);

    try {
        resolve(InstalledRuntimeLifecycle::class)->refresh();
        expect($provider->registrations)->toBe(['runtime']);
    } finally {
        $console->setValue(app(), $before);
        request()->server->set('argv', $previous);
    }
})->with(['capell:install', 'package:discover']);

it('keeps an extension that was on switched off in the installer until something is installed again', function (): void {
    CapellCore::registerPackage(BootCallbackRuntimeFixture::$packageName, serviceProviderClass: BootCallbackRuntimeFixture::class);
    CapellCore::forcePackageInstalled(BootCallbackRuntimeFixture::$packageName, false);
    $listening = app()->register(RuntimeLifecycleFixture::class);
    $installed = app()->register(BootCallbackRuntimeFixture::class);
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $previous = request()->server('argv');
    request()->server->set('argv', ['artisan', 'capell:install', '--force']);

    try {
        resolve(InstalledRuntimeLifecycle::class)->refresh();
        expect($listening->registrations)->toBe([]);

        // The installer empties the database, and this one was not chosen again.
        CapellCore::markPackageUninstalled(RuntimeLifecycleFixture::$packageName);
        InstallPackageAction::run(CapellCore::getPackage(BootCallbackRuntimeFixture::$packageName));
        expect($installed->registrations)->toBe(['runtime'])
            ->and($listening->registrations)->toBe([]);

        InstallPackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName));
        expect($listening->registrations)->toBe(['runtime']);
    } finally {
        request()->server->set('argv', $previous);
    }
});

it('switches the extensions of an unfinished installation on once the installer goes on with it', function (): void {
    CapellCore::registerPackage(BootCallbackRuntimeFixture::$packageName, serviceProviderClass: BootCallbackRuntimeFixture::class);
    CapellCore::forcePackageInstalled(BootCallbackRuntimeFixture::$packageName, false);
    $earlier = app()->register(RuntimeLifecycleFixture::class);
    app()->register(BootCallbackRuntimeFixture::class);
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $previous = request()->server('argv');
    request()->server->set('argv', ['artisan', 'capell:install']);

    try {
        resolve(InstalledRuntimeLifecycle::class)->refresh();
        InstallPackageAction::run(CapellCore::getPackage(BootCallbackRuntimeFixture::$packageName));
    } finally {
        request()->server->set('argv', $previous);
    }

    expect($earlier->registrations)->toBe(['runtime']);
});

it('never repeats a listener or a completed provider after a mid-hook exception', function (): void {
    $runtime = resolve(InstalledRuntimeLifecycle::class);
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $calls = 0;
    $runtime->register(RuntimeLifecycleFixture::class, RuntimeLifecycleFixture::$packageName, 'runtime', function () use (&$calls): void {
        $calls++;
    });
    $runtime->register(OrdinaryRuntimeChildFixture::class, RuntimeLifecycleFixture::$packageName, 'admin', function (): void {
        resolve(Dispatcher::class)->listen('runtime.partial', static function (): void {});
        throw new RuntimeException('after listener');
    });
    expect(fn () => $runtime->refresh())->toThrow(RuntimeException::class, 'after listener');
    expect(fn () => $runtime->refresh())->toThrow(RuntimeException::class, 'fresh application');
    expect($calls)->toBe(1)
        ->and(resolve(Dispatcher::class)->getRawListeners()['runtime.partial'])->toHaveCount(1);
});

it('replays provider callbacks without keeping them or starting the package again', function (bool $installed): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    if ($installed) {
        InstallPackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName));
    }

    $callbacks = new ReflectionProperty(app(), 'bootedCallbacks');
    $before = count($callbacks->getValue(app()));
    for ($iteration = 0; $iteration < 100; $iteration++) {
        $provider->callBootedCallbacks();
    }

    expect(count($callbacks->getValue(app())))->toBe($before)
        ->and($provider->registrations)->toBe($installed ? ['runtime'] : []);
})->with([false, true]);

it('orders provider enrolment through the loader in an already booted application', function (): void {
    LoaderDependentRuntimeFixture::$order = [];
    $registry = new CapellPackageRegistry;
    foreach (['test/loader-dependent' => LoaderDependentRuntimeFixture::class, 'test/loader-dependency' => LoaderDependencyRuntimeFixture::class] as $name => $provider) {
        $manifest = CapellManifestData::fromArray(capellManifestV3Array(name: $name, providers: ['runtime' => [$provider]]));
        CapellCore::registerManifestPackage($manifest, '1.0.0');
        CapellCore::markPackageInstalled($name);
        $registry->register($manifest);
    }

    CapellCore::getPackage('test/loader-dependent')->requirements = ['test/loader-dependency'];
    new CapellPackageLoader(app(), $registry)->loadProviders();
    expect(LoaderDependentRuntimeFixture::$order)->toBe(['dependency', 'dependent']);
});

it('does not boot an unloaded legacy provider when enabling its package', function (): void {
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(name: 'test/unloaded-legacy', providers: ['runtime' => [UnloadedLegacyRuntimeFixture::class]]));
    CapellCore::registerManifestPackage($manifest, '1.0.0');
    CapellCore::markPackageDisabled($manifest->name);
    EnablePackageAction::run(CapellCore::getPackage($manifest->name));
    expect(app()->providerIsLoaded(UnloadedLegacyRuntimeFixture::class))->toBeFalse();
});

it('refuses in tests to leave a package switched off when only some of its providers are loaded', function (): void {
    $package = CapellCore::getPackage(RuntimeLifecycleFixture::$packageName);
    $package->manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: $package->name,
        providers: ['runtime' => [RuntimeLifecycleFixture::class, UnloadedLegacyRuntimeFixture::class]],
    ));
    $provider = app()->register(RuntimeLifecycleFixture::class);
    CapellCore::markPackageInstalled($package->name);

    expect(fn () => resolve(InstalledRuntimeLifecycle::class)->refresh())
        ->toThrow(RuntimeException::class, 'Also load: ' . UnloadedLegacyRuntimeFixture::class)
        ->and($provider->registrations)->toBe([]);
});

it('refuses in tests to leave a package switched off once the application boots with only some of its providers', function (): void {
    $package = CapellCore::getPackage(RuntimeLifecycleFixture::$packageName);
    $package->manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: $package->name,
        providers: ['runtime' => [RuntimeLifecycleFixture::class, UnloadedLegacyRuntimeFixture::class]],
    ));
    CapellCore::markPackageInstalled($package->name);
    $runtime = resolve(InstalledRuntimeLifecycle::class);
    $ran = false;
    $runtime->register(RuntimeLifecycleFixture::class, $package->name, 'runtime', static function () use (&$ran): void {
        $ran = true;
    });

    expect(fn () => $runtime->refreshForBootstrap())
        ->toThrow(RuntimeException::class, 'Also load: ' . UnloadedLegacyRuntimeFixture::class)
        ->and($ran)->toBeFalse();
});

it('lets a test register the providers of a package one at a time after boot', function (): void {
    $package = CapellCore::getPackage(RuntimeLifecycleFixture::$packageName);
    $package->manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: $package->name,
        providers: ['runtime' => [RuntimeLifecycleFixture::class, UnloadedLegacyRuntimeFixture::class]],
    ));
    CapellCore::markPackageInstalled($package->name);

    $provider = app()->register(RuntimeLifecycleFixture::class);
    app()->register(UnloadedLegacyRuntimeFixture::class);
    resolve(InstalledRuntimeLifecycle::class)->refresh();

    expect($provider->registrations)->toBe(['runtime']);
});

it('does not refresh panel surfaces when enabling a non-adopting package', function (): void {
    Event::fake([InstalledRuntimeRefreshed::class]);
    CapellCore::registerPackage('test/nonadopting', serviceProviderClass: LegacyEnableRuntimeFixture::class);
    EnablePackageAction::run(CapellCore::getPackage('test/nonadopting'));
    Event::assertNotDispatched(InstalledRuntimeRefreshed::class);
});

it('rejects sandbox lifecycle operations before any member state or install side effect changes', function (string $operation): void {
    $package = CapellCore::getPackage(RuntimeLifecycleFixture::$packageName);
    $package->installAction = SandboxInstallRuntimeFixture::class;

    SandboxInstallRuntimeFixture::$calls = 0;
    $package->kind = 'bundle';
    CapellCore::registerPackage('test/sandbox-member');
    $package->requirements = ['test/sandbox-member'];
    $original = app();
    resolve(InstalledRuntimeLifecycle::class);
    Container::setInstance(clone $original);
    try {
        expect(fn () => $operation === 'install' ? InstallPackageAction::run($package) : EnablePackageAction::run($package))
            ->toThrow(RuntimeException::class, 'owning application');
    } finally {
        Container::setInstance($original);
    }

    expect(SandboxInstallRuntimeFixture::$calls)->toBe(0)
        ->and(CapellCore::isPackageEnabled($package->name))->toBeFalse()
        ->and(CapellCore::isPackageEnabled('test/sandbox-member'))->toBeFalse();
})->with(['install', 'enable']);

it('signals a restart only after a whole bundle and never during boot, callback replay or a request', function (): void {
    $wholeBundleInstalledAtSignal = [];
    Event::listen(KeyWritten::class, static function (KeyWritten $event) use (&$wholeBundleInstalledAtSignal): void {
        if ($event->key === 'illuminate:queue:restart') {
            $wholeBundleInstalledAtSignal[] = CapellCore::isPackageInstalled('test/member-two')
                && CapellCore::isPackageInstalled(RuntimeLifecycleFixture::$packageName);
        }
    });
    $provider = app()->register(RuntimeLifecycleFixture::class);
    $provider->callBootedCallbacks();

    $bundle = CapellCore::getPackage(RuntimeLifecycleFixture::$packageName);
    $bundle->kind = 'bundle';
    foreach (['test/member-one', 'test/member-two'] as $name) {
        CapellCore::registerPackage($name);
    }

    $bundle->requirements = ['test/member-one', 'test/member-two'];
    expect($wholeBundleInstalledAtSignal)->toBe([]);
    InstallPackageAction::run($bundle);
    expect($wholeBundleInstalledAtSignal)->not->toBe([])->not->toContain(false);

    $wholeBundleInstalledAtSignal = [];
    $provider->callBootedCallbacks();
    resolve(InstalledRuntimeLifecycle::class)->refresh();
    Route::get('/runtime-request', static fn (): string => 'ready');
    $this->get('/runtime-request')->assertOk();
    expect($wholeBundleInstalledAtSignal)->toBe([]);
});

it('does not signal a restart for an incomplete bundle after a member succeeded', function (): void {
    Cache::forget('illuminate:queue:restart');
    $bundle = CapellCore::getPackage(RuntimeLifecycleFixture::$packageName);
    $bundle->kind = 'bundle';
    foreach (['test/member-one', 'test/member-two'] as $name) {
        CapellCore::registerPackage($name);
    }

    $bundle->requirements = ['test/member-one', 'test/member-two'];
    CapellCore::getPackage('test/member-two')->installAction = FailingBundleRuntimeFixture::class;
    expect(fn () => InstallPackageAction::run($bundle))->toThrow(RuntimeException::class, 'member failed');
    expect(CapellCore::isPackageInstalled('test/member-one'))->toBeFalse()
        ->and(Cache::get('illuminate:queue:restart'))->toBeNull();
});

it('round three waits for Composer main adopters outside manifest buckets', function (): void {
    LoaderDependentRuntimeFixture::$order = [];
    foreach (['test/loader-dependent' => ComposerDependentRuntimeFixture::class, 'test/loader-dependency' => ComposerDependencyRuntimeFixture::class] as $name => $provider) {
        CapellCore::registerPackage($name, serviceProviderClass: $provider);
        CapellCore::markPackageInstalled($name);
    }

    CapellCore::getPackage('test/loader-dependent')->requirements = ['test/loader-dependency'];
    app()->register(ComposerDependentRuntimeFixture::class);
    expect(LoaderDependentRuntimeFixture::$order)->toBe([]);
    app()->register(ComposerDependencyRuntimeFixture::class);
    expect(LoaderDependentRuntimeFixture::$order)->toBe(['dependency', 'dependent']);
});

it('round three clears persisted activation caches before success for every operation', function (string $operation): void {
    $package = CapellCore::getPackage(RuntimeLifecycleFixture::$packageName);
    app()->register(RuntimeLifecycleFixture::class);
    $routes = resolve(Router::class)->getRoutes();
    throw_unless($routes instanceof RouteCollection, RuntimeException::class, 'Expected uncached fixture routes.');
    $paths = [app()->getCachedRoutesPath(), app()->getCachedConfigPath()];
    foreach ($paths as $path) {
        file_put_contents($path, '<?php return ' . var_export($path === app()->getCachedRoutesPath() ? $routes->compile() : config()->all(), true) . ';');
    }

    try {
        match ($operation) {
            'install' => InstallPackageAction::run($package),
            'enable' => EnablePackageAction::run($package),
            'refresh' => RefreshInstalledPackageRuntimeAction::run($package),
            default => throw new LogicException('Unknown runtime operation.'),
        };
        foreach ($paths as $path) {
            expect(file_exists($path))->toBeFalse();
        }
    } finally {
        foreach ($paths as $path) {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }
})->with(['install', 'enable', 'refresh']);

it('round three logs a caught hook cause once with diagnostic context', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    $provider->fail = true;
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $logger = Log::spy();
    $runtime = resolve(InstalledRuntimeLifecycle::class);
    expect(fn () => $runtime->refresh())->toThrow(RuntimeException::class, 'fixture failure');
    expect(fn () => $runtime->refresh())->toThrow(RuntimeException::class);
    $logger->shouldHaveReceived('error')->once()->withArgs(static fn (string $message, array $context): bool => $context['package'] === RuntimeLifecycleFixture::$packageName
        && $context['provider'] === RuntimeLifecycleFixture::class && $context['step'] === 'installed-runtime-hook'
        && is_string($context['exception']) && str_contains($context['exception'], 'fixture failure'));
});

it('reports pending retained process activation through the install progress channel', function (): void {
    config(['octane.server' => 'swoole']);
    $reporter = new InstallSupportActionReporter;
    InstallPackageAction::run(CapellCore::getPackage(RuntimeLifecycleFixture::$packageName), reporter: $reporter);
    expect(array_column($reporter->lines, 1))->toContain(__('capell-core::runtime-refresh.retained_reload_required'));
});

it('continues independent bootstrap activation after a hook fails', function (): void {
    $runtime = resolve(InstalledRuntimeLifecycle::class);
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    CapellCore::registerPackage('test/independent-runtime');
    CapellCore::markPackageInstalled('test/independent-runtime');
    $runtime->register(RuntimeLifecycleFixture::class, RuntimeLifecycleFixture::$packageName, 'runtime', static function (): void {
        throw new RuntimeException('one failed package');
    });
    $ran = false;
    $runtime->register(OrdinaryRuntimeChildFixture::class, 'test/independent-runtime', 'runtime', static function () use (&$ran): void {
        $ran = true;
    });
    $runtime->refreshForBootstrap();
    expect($ran)->toBeTrue()->and(CapellCore::isPackageInstalled(RuntimeLifecycleFixture::$packageName))->toBeFalse();
});

it('says whether a package starts with the application or was turned on while it runs', function (): void {
    $runtime = resolve(InstalledRuntimeLifecycle::class);
    $starting = [];
    Event::listen(InstalledRuntimeRefreshed::class, static function (InstalledRuntimeRefreshed $event) use (&$starting): void {
        $starting[$event->package->name] = $event->applicationStarting;
    });

    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $runtime->register(RuntimeLifecycleFixture::class, RuntimeLifecycleFixture::$packageName, 'runtime', static fn (): null => null);
    $runtime->refreshForBootstrap();

    CapellCore::registerPackage('test/independent-runtime');
    CapellCore::markPackageInstalled('test/independent-runtime');
    $runtime->register(OrdinaryRuntimeChildFixture::class, 'test/independent-runtime', 'runtime', static fn (): null => null);
    $runtime->refresh();

    expect($starting)->toBe([RuntimeLifecycleFixture::$packageName => true, 'test/independent-runtime' => false]);
});

// Bug caught: the panels are made just before a package is turned on, which turned it on as if it had been on all along.
it('does not take a package for an old one when the work before its activation turns it on', function (): void {
    $runtime = resolve(InstalledRuntimeLifecycle::class);
    $starting = [];
    Event::listen(InstalledRuntimeRefreshed::class, static function (InstalledRuntimeRefreshed $event) use (&$starting): void {
        $starting[$event->package->name] = $event->applicationStarting;
    });
    $runtime->beforeLateActivation(static function () use ($runtime): void {
        $runtime->refreshForBootstrap();
    });

    CapellCore::registerPackage('test/independent-runtime');
    CapellCore::markPackageInstalled('test/independent-runtime');
    $runtime->register(OrdinaryRuntimeChildFixture::class, 'test/independent-runtime', 'runtime', static fn (): null => null);
    $runtime->refresh();

    expect($starting)->toBe(['test/independent-runtime' => false]);
});

it('does not log the original hook exception again through the exception handler', function (): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    $provider->fail = true;
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    $logger = Log::spy();
    try {
        resolve(InstalledRuntimeLifecycle::class)->refresh();
    } catch (RuntimeException $runtimeException) {
        report($runtimeException);
    }

    $logger->shouldHaveReceived('error')->once();
});

it('keeps unrelated lifecycle commands available after a package hook failure', function (string $operation): void {
    $provider = app()->register(RuntimeLifecycleFixture::class);
    $provider->fail = true;
    CapellCore::markPackageInstalled(RuntimeLifecycleFixture::$packageName);
    expect(fn () => resolve(InstalledRuntimeLifecycle::class)->refresh())->toThrow(RuntimeException::class);
    CapellCore::registerPackage('test/unrelated-operation');
    $package = CapellCore::getPackage('test/unrelated-operation');
    match ($operation) {
        'install' => InstallPackageAction::run($package),
        'enable' => EnablePackageAction::run($package),
        'refresh' => RefreshInstalledPackageRuntimeAction::run($package),
        default => throw new LogicException('Unknown runtime operation.'),
    };
    expect(resolve(InstalledRuntimeLifecycle::class)->packageFailed($package->name))->toBeFalse();
})->with(['install', 'enable', 'refresh']);
