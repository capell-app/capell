<?php

declare(strict_types=1);

use Capell\Admin\Support\Redirects\RedirectHealthRequestCache;
use Capell\Admin\Support\UserMenu\UserMenuItemResolver;
use Capell\Core\Actions\PublicRead\WithdrawPublicReadProjectionsAction;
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
use Capell\Core\Support\Media\ImageUrlPolicy;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Core\Support\Security\SiteOwnedHosts;
use Capell\Frontend\Support\Assets\PublicFrontendAssetUrl;
use Capell\Frontend\Support\Cache\PageListingCache;
use Capell\Frontend\Support\Cache\PageModelCache;
use Capell\Frontend\Support\Cache\PublicPageRenderDataCache;
use Capell\Frontend\Support\Error\ErrorPageRegenerationQueue;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Capell\Frontend\Support\Render\PublicViewQueryGuard;
use Capell\Frontend\Support\View\ThemeViewRegistrar;
use Capell\Marketplace\Actions\BuildMarketplaceInstallOperationsSummaryAction;
use Capell\Marketplace\Filament\Support\MarketplaceCatalogueRecordProvider;
use Capell\Marketplace\Support\MarketplaceInstanceResolver;
use Filament\Support\Livewire\Partials\DataStoreOverride;
use Illuminate\Contracts\View\Factory;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\WorkerStarting;
use Livewire\Mechanisms\DataStore;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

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

it('sees in the next operation that another process took a permission from a role', function (): void {
    $registrar = resolve(PermissionRegistrar::class);
    $role = Role::findOrCreate('octane-role', 'web');
    $taken = Permission::findOrCreate('View:Octane', 'web');
    $role->givePermissionTo($taken);
    $roleHolds = static function () use ($registrar, $role): bool {
        $permission = $registrar->getPermissions(['name' => 'View:Octane'])->first();

        return $permission instanceof Permission && in_array($role->getKey(), $permission->roles->modelKeys(), true);
    };

    expect($roleHolds())->toBeTrue();

    // The other process changes the database and empties the shared cache. It cannot reach the memory of this one.
    $role->permissions()->detach($taken);
    $registrar->getCacheRepository()->forget($registrar->cacheKey);

    new FlushResettableState(app())->handle();

    expect($roleHolds())->toBeFalse();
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
    (new CapellCacheManager)->setToCache('octane-operation', 'operation-two');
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

it('passes over tagged services without the reset contract and still resets the rest', function (): void {
    $resettable = new class implements Resettable
    {
        public int $flushes = 0;

        public function flushOctaneState(): void
        {
            $this->flushes++;
        }
    };

    app()->instance('capell.test-not-resettable', new stdClass);
    app()->instance('capell.test-resettable-after', $resettable);
    app()->tag(['capell.test-not-resettable', 'capell.test-resettable-after'], Resettable::TAG);

    new FlushResettableState(app())->handle();

    expect($resettable->flushes)->toBe(1);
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
    (new CapellCacheManager)->setToCache('octane-central-acceptance', 'operation-two');

    $lockdownFile = storage_path('framework/testing/octane-lockdown-' . uniqid() . '.json');
    config(['capell.lockdown.file' => $lockdownFile]);
    File::ensureDirectoryExists(dirname($lockdownFile));
    /** @var LockdownStore $lockdown */
    $lockdown = $application->make(LockdownStore::class);
    $lockdown->flushOctaneState();

    expect($lockdown->active())->toBeFalse();
    File::put($lockdownFile, json_encode(['active' => true], JSON_THROW_ON_ERROR));

    if (! $application->bound(ThemeViewRegistrar::class)) {
        $application->instance(ThemeViewRegistrar::class, new ThemeViewRegistrar($application->make(Factory::class)->getFinder()));
        $application->tag([ThemeViewRegistrar::class], Resettable::TAG);
    }

    $themeViews = storage_path('framework/testing/octane-theme-' . uniqid());
    $themeView = 'octane-theme-only-' . uniqid();
    File::ensureDirectoryExists($themeViews);
    File::put($themeViews . '/' . $themeView . '.blade.php', '<div>Operation one</div>');
    $application->make(ThemeViewRegistrar::class)->register([$themeViews], 'operation-one');
    expect($application->make(Factory::class)->exists('capell::' . $themeView))->toBeTrue();

    /** @var UnfinishedClearings $clearings */
    $clearings = $application->make(UnfinishedClearings::class);
    expect($clearings->expect(DB::getDefaultConnection()))->not->toBeNull()
        ->and($clearings->areWaiting())->toBeFalse();

    /** @var AfterSave $afterSave */
    $afterSave = $application->make(AfterSave::class);
    $interruptedWork = new Fiber(static fn () => $afterSave->once('operation-one', static fn (): mixed => Fiber::suspend()));
    $interruptedWork->start();

    expect($afterSave->isWaiting())->toBeTrue();

    $application->forgetScopedInstances();
    new FlushResettableState($application)->handle();

    foreach ($scopedServices as $class) {
        expect($application->make($class))->not->toBe($firstOperation->get($class), sprintf('Scoped service [%s] leaked between operations', $class));
    }

    expect($afterSave->isWaiting())->toBeFalse()
        ->and($clearings->areWaiting())->toBeTrue();

    DB::table(WithdrawPublicReadProjectionsAction::TABLE)->where('step', UnfinishedClearings::STEP)->delete();

    expect($cache->getFromCache('octane-central-acceptance'))->toBe('operation-two')
        ->and($lockdown->active())->toBeTrue()
        ->and($application->make(Factory::class)->exists('capell::' . $themeView))->toBeFalse()
        ->and(array_keys($packages->all()))->toBe($bootManifestNames);

    $interruptedWork->resume();
    File::delete($lockdownFile);
    File::deleteDirectory($themeViews);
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
