<?php

declare(strict_types=1);

use Capell\Admin\Support\Redirects\RedirectHealthRequestCache;
use Capell\Admin\Support\UserMenu\UserMenuItemResolver;
use Capell\Core\Data\AssetData;
use Capell\Core\Data\PageTypeData;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Octane\FlushResettableState;
use Capell\Core\Octane\Resettable;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Cache\UnfinishedClearings;
use Capell\Core\Support\CapellCoreManager;
use Capell\Core\Support\Components\ComponentRegistry;
use Capell\Core\Support\HostMonitor\SchedulerRunRecorder;
use Capell\Core\Support\Marketplace\CommercialCatalogueStore;
use Capell\Core\Support\Marketplace\ExtensionCommercialPolicy;
use Capell\Core\Support\Marketplace\SignedPackageLicenceManifest;
use Capell\Core\Support\Media\ImageUrlPolicy;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Packages\ExtensionQuarantineGate;
use Capell\Core\Support\Permissions\AccessReadMemo;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Core\Support\Security\SiteOwnedHosts;
use Capell\Core\Tests\Support\Octane\SingletonLifetime;
use Capell\Core\Tests\Support\Octane\SingletonLifetimeInventory;
use Capell\Frontend\Support\Assets\PublicFrontendAssetUrl;
use Capell\Frontend\Support\Cache\PageListingCache;
use Capell\Frontend\Support\Cache\PageModelCache;
use Capell\Frontend\Support\Cache\PublicPageRenderDataCache;
use Capell\Frontend\Support\Error\ErrorPageRegenerationQueue;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Capell\Frontend\Support\Render\PublicViewQueryGuard;
use Capell\Frontend\Support\View\ThemeViewRegistrar;
use Capell\Marketplace\Actions\BuildMarketplaceInstallOperationsSummaryAction;
use Capell\Marketplace\Filament\Support\MarketplaceCatalogueRecordProvider;
use Capell\Marketplace\Support\MarketplaceInstanceResolver;
use Filament\Support\Livewire\Partials\DataStoreOverride;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\File;
use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\WorkerStarting;
use Livewire\Mechanisms\DataStore;

require_once dirname(__DIR__, 2) . '/Support/Octane/SingletonLifetime.php';
require_once dirname(__DIR__, 2) . '/Support/Octane/SingletonLifetimeInventory.php';

it('flushes tagged resettable services', function (): void {
    $resettable = new class implements Resettable
    {
        public int $flushes = 0;

        public function flushOctaneState(): void
        {
            $this->flushes++;
        }
    };

    app()->instance('capell.test-resettable', $resettable);
    app()->tag(['capell.test-resettable'], Resettable::TAG);

    new FlushResettableState(app())->handle();

    expect($resettable->flushes)->toBe(1);
});

it('starts the next operation with fresh core runtime state and preserved boot registrations', function (): void {
    $componentRoot = storage_path('framework/testing/octane-components-' . uniqid());
    $cacheRoot = storage_path('framework/testing/octane-component-cache-' . uniqid());
    File::ensureDirectoryExists($componentRoot . '/widgets');
    File::put($componentRoot . '/widgets/first.blade.php', '<div>First</div>');

    config([
        'cache.default' => 'array',
        'capell.cache_path' => $cacheRoot,
        'capell.default_pages' => ['home'],
    ]);

    /** @var CapellCoreManager $manager */
    $manager = resolve(CapellCoreManager::class);
    /** @var CapellPackageRegistry $packages */
    $packages = resolve(CapellPackageRegistry::class);
    $manifestNames = array_keys($packages->all());

    $manager
        ->registerComponent('Boot', 'registered', 'boot.registered')
        ->registerDiscoverableComponents($componentRoot)
        ->registerAsset(new AssetData('OctaneAsset', Site::class))
        ->registerPageType(new PageTypeData('octane-page', Site::class))
        ->registerModels([Site::class]);
    $manager::registerModelRelations('octane-model', 'translations');
    $bootModels = $manager->getModels();

    expect($manager->getComponent('Widgets', 'first'))->toBe('first')
        ->and($bootModels)->toHaveKey('Site', Site::class)
        ->and($manager->getDefaultPages()->keys()->all())->toBe(['home'])
        ->and($manager->rememberCache('octane-operation', fn (): string => 'operation-one'))->toBe('operation-one');

    /** @var CapellCacheManager $cache */
    $cache = resolve(CapellCacheManager::class);
    expect($cache->runtimeDiagnostics()->fillCount)->toBeGreaterThan(0);

    $manager->cacheComponents();
    $manager->restoreCachedComponents();
    $manager->getPackages();

    File::delete($componentRoot . '/widgets/first.blade.php');
    File::put($componentRoot . '/widgets/second.blade.php', '<div>Second</div>');
    File::delete($manager->getComponentCachePath());
    $normalizeCacheKey = new ReflectionMethod($cache, 'normalizeCacheKey');
    $cacheRepository = new ReflectionMethod($cache, 'getCacheInstance');
    $cacheRepository->invoke($cache)->put(
        $normalizeCacheKey->invoke($cache, 'octane-operation'),
        'operation-two',
    );
    config(['capell.default_pages' => ['contact']]);
    $manager->registerPackage('vendor/operation-two');

    new FlushResettableState(app())->handle();

    expect($manager->hasComponent('Widgets', 'first'))->toBeFalse()
        ->and($manager->getComponent('Widgets', 'second'))->toBe('second')
        ->and($manager->hasCachedComponents())->toBeFalse()
        ->and($manager->getModels())->toBe($bootModels)
        ->and($manager->getDefaultPages()->keys()->all())->toBe(['contact'])
        ->and($manager->getFromCache('octane-operation'))->toBe('operation-two')
        ->and($manager->getComponents('Boot'))->toBe(['registered' => 'boot.registered'])
        ->and($manager->hasAsset('OctaneAsset'))->toBeTrue()
        ->and($manager->hasPageType('octane-page'))->toBeTrue()
        ->and($manager::getModelRelations('octane-model'))->toBe(['translations'])
        ->and($manager->getPackages()->keys()->all())->toContain('vendor/operation-two')
        ->and(array_keys($packages->all()))->toBe($manifestNames)
        ->and($cache->runtimeDiagnostics()->fillCount)->toBeGreaterThan(0);

    File::deleteDirectory($componentRoot);
    File::deleteDirectory($cacheRoot);
});

it('ignores tagged services that do not implement the reset contract', function (): void {
    app()->instance('capell.test-not-resettable', new stdClass);
    app()->tag(['capell.test-not-resettable'], Resettable::TAG);

    new FlushResettableState(app())->handle();

    expect(true)->toBeTrue();
});

it('registers singleton request-caching core services for Octane reset', function (): void {
    $resettableServices = collect(app()->tagged(Resettable::TAG));

    expect($resettableServices->contains(fn (object $service): bool => $service instanceof CapellCoreManager))->toBeTrue()
        ->and($resettableServices->contains(fn (object $service): bool => $service instanceof ComponentRegistry))->toBeTrue()
        ->and($resettableServices->contains(fn (object $service): bool => $service instanceof LockdownStore))->toBeTrue()
        ->and($resettableServices->contains(fn (object $service): bool => $service instanceof ImageUrlPolicy))->toBeFalse();
});

it('flushes resettable services when an Octane operation terminates', function (): void {
    $baseApplication = app();
    $sandbox = clone $baseApplication;
    $resettable = new class implements Resettable
    {
        public int $flushes = 0;

        public function flushOctaneState(): void
        {
            $this->flushes++;
        }
    };

    $sandbox->instance('capell.test-octane-resettable', $resettable);
    $sandbox->tag(['capell.test-octane-resettable'], Resettable::TAG);

    event(new readonly class($baseApplication, $sandbox) implements OperationTerminated
    {
        public function __construct(
            public Application $app,
            public Application $sandbox,
        ) {}

        public function app(): Application
        {
            return $this->app;
        }

        public function sandbox(): Application
        {
            return $this->sandbox;
        }
    });

    expect($resettable->flushes)->toBe(1)
        ->and(collect($baseApplication->tagged(Resettable::TAG))->contains($resettable))->toBeFalse();
});

it('runs two operations without leaking classified Capell state', function (): void {
    $application = app();
    $packages = $application->make(CapellPackageRegistry::class);
    $bootManifestNames = array_keys($packages->all());

    $scopedServices = array_values(array_filter([
        ImageUrlPolicy::class,
        UserMenuItemResolver::class,
        RedirectHealthRequestCache::class,
        FrontendResponseRendererRegistry::class,
        ErrorPageRegenerationQueue::class,
        PublicViewQueryGuard::class,
        PublicFrontendAssetUrl::class,
        PageListingCache::class,
        PageModelCache::class,
        PublicPageRenderDataCache::class,
        MarketplaceCatalogueRecordProvider::class,
        MarketplaceInstanceResolver::class,
        BuildMarketplaceInstallOperationsSummaryAction::class,
        ...($application->bound(DataStore::class) && $application->make(DataStore::class) instanceof DataStoreOverride
            ? [DataStore::class]
            : []),
    ], $application->bound(...)));

    $firstOperation = collect($scopedServices)
        ->mapWithKeys(static fn (string $class): array => [$class => $application->make($class)]);

    /** @var CapellCacheManager $cache */
    $cache = $application->make(CapellCacheManager::class);
    $cache->rememberCache('octane-central-acceptance', static fn (): string => 'operation-one');
    /** @var LockdownStore $lockdown */
    $lockdown = $application->make(LockdownStore::class);
    $lockdownState = new ReflectionProperty($lockdown, 'cachedData');
    $lockdownState->setValue($lockdown, ['operation' => 'one']);
    if (! $application->bound(ThemeViewRegistrar::class)) {
        $application->instance(ThemeViewRegistrar::class, new ThemeViewRegistrar($application->make('view.finder')));
        $application->tag([ThemeViewRegistrar::class], Resettable::TAG);
    }

    /** @var ThemeViewRegistrar $themeViews */
    $themeViews = $application->make(ThemeViewRegistrar::class);
    $themeViews->register([], 'operation-one');

    $registeredTheme = new ReflectionProperty($themeViews, 'registeredKey');
    $openSaves = new ReflectionProperty(UnfinishedClearings::class, 'open');
    $openSaves->setValue($application->make(UnfinishedClearings::class), ['operation-one' => true]);

    $afterSaveIsRunning = new ReflectionProperty(AfterSave::class, 'running');
    $afterSaveIsRunning->setValue($application->make(AfterSave::class), true);

    $application->forgetScopedInstances();
    new FlushResettableState($application)->handle();

    foreach ($scopedServices as $class) {
        expect($application->make($class))->not->toBe($firstOperation->get($class), sprintf('Scoped service [%s] leaked between operations', $class));
    }

    $localCache = new ReflectionProperty($cache, 'localCache');
    expect($localCache->getValue($cache))->toBe([])
        ->and($lockdownState->getValue($lockdown))->toBeNull()
        ->and($registeredTheme->getValue($themeViews))->toBeNull()
        ->and($openSaves->getValue($application->make(UnfinishedClearings::class)))->toBe([])
        ->and($afterSaveIsRunning->getValue($application->make(AfterSave::class)))->toBeFalse()
        ->and(array_keys($packages->all()))->toBe($bootManifestNames)
        ->and(collect(SingletonLifetimeInventory::mutableSingletons())
            ->where('lifetime', SingletonLifetime::RequestMutable)
            ->keys()
            ->all())
        ->toEqualCanonicalizing([
            CapellCoreManager::class,
            CapellCacheManager::class,
            AfterSave::class,
            UnfinishedClearings::class,
            ComponentRegistry::class,
            LockdownStore::class,
            ExtensionQuarantineGate::class,
            AccessReadMemo::class,
            CommercialCatalogueStore::class,
            SignedPackageLicenceManifest::class,
            ExtensionCommercialPolicy::class,
            ThemeViewRegistrar::class,
            FrontendLocaleScope::class,
            SchedulerRunRecorder::class,
        ]);
});

it('starts each queued job with fresh operation state, but leaves a sync job inside its operation', function (): void {
    $site = Site::factory()->createOne();
    expect(SiteOwnedHosts::contains('added-later.test'))->toBeFalse();
    SiteDomain::factory()->createOne(['site_id' => $site->id, 'domain' => 'added-later.test']);

    $operationState = new class implements Resettable
    {
        public int $flushes = 0;

        public function flushOctaneState(): void
        {
            $this->flushes++;
        }
    };
    app()->instance('capell.test-operation-state', $operationState);
    app()->tag(['capell.test-operation-state'], Resettable::TAG);

    // A sync job runs inside the operation that dispatched it, so that operation keeps its state.
    event(new JobProcessing('sync', new SyncJob(app(), '{}', 'sync', 'default')));

    expect($operationState->flushes)->toBe(0)
        ->and(SiteOwnedHosts::contains('added-later.test'))->toBeFalse();

    // A worker keeps one request object for every job, so only the reset shows it the new domain.
    event(new JobProcessing('redis', new FakeJob));

    expect($operationState->flushes)->toBe(1)
        ->and(SiteOwnedHosts::contains('added-later.test'))->toBeTrue();
});

it('starts an Octane worker without state read while it booted', function (): void {
    $operationState = new class implements Resettable
    {
        public int $flushes = 0;

        public function flushOctaneState(): void
        {
            $this->flushes++;
        }
    };
    app()->instance('capell.test-boot-state', $operationState);
    app()->tag(['capell.test-boot-state'], Resettable::TAG);

    event(new WorkerStarting(app()));

    expect($operationState->flushes)->toBe(1);
});
