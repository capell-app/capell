<?php

declare(strict_types=1);

namespace Capell\Frontend\Providers;

use Capell\Core\Contracts\Diagnostics\NamesRequestSubject;
use Capell\Core\Contracts\Extensions\RecordsExtensionContributionReceipt;
use Capell\Core\Contracts\FrontendRouteReservationContributor;
use Capell\Core\Contracts\InteractionTargetCapabilityContributor;
use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Contracts\Rendering\FrontendResourceContributor;
use Capell\Core\Contracts\RuntimeRefreshWarmer;
use Capell\Core\Contracts\Security\ProvidesCspHashSources;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Data\VendorAssetData;
use Capell\Core\Enums\FrontendRuntime;
use Capell\Core\Events\InstalledRuntimeRefreshed;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Octane\Resettable;
use Capell\Core\Support\Assets\FinishedStylesheetRegistry;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptContext;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\Extensions\ExtensionOrderingAudit;
use Capell\Core\Support\Install\ApplicationInstallation;
use Capell\Core\Support\Migration\MigrationFilesystem;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Privacy\ConsentSettings;
use Capell\Core\Support\Registries\TaggedProviderRegistry;
use Capell\Core\Support\Scheduling\RunScheduledCommandInProcess;
use Capell\Core\Support\Settings\SettingsGroupMetadata;
use Capell\Core\Support\Themes\LayoutViewRegistry;
use Capell\Frontend\Actions\ApplyFrontendRouteReservationsAction;
use Capell\Frontend\Actions\BuildFrontendResourceDebugOverlayPayloadAction;
use Capell\Frontend\Actions\BuildPageFrontendResourceDiagnosticsAction;
use Capell\Frontend\Actions\BuildPublicAssetIndexDataAction;
use Capell\Frontend\Actions\BuildPublicAssetTileDataAction;
use Capell\Frontend\Actions\BuildPublicBodyDataAction;
use Capell\Frontend\Actions\BuildPublicHeadDataAction;
use Capell\Frontend\Actions\BuildPublicHeaderDataAction;
use Capell\Frontend\Actions\BuildPublicListItemDataAction;
use Capell\Frontend\Actions\BuildPublicMainLayoutDataAction;
use Capell\Frontend\Actions\BuildPublicMediaAssetDataAction;
use Capell\Frontend\Actions\BuildPublicNeighborLinkDataAction;
use Capell\Frontend\Actions\BuildPublicPageAssetDataAction;
use Capell\Frontend\Actions\BuildPublicPageResultsContentDataAction;
use Capell\Frontend\Actions\FillPublicDateFormatAction;
use Capell\Frontend\Actions\Fragments\ResolvePublicFragmentContentVersionAction;
use Capell\Frontend\Actions\GetLayoutContainerWidthAction;
use Capell\Frontend\Actions\WarmCriticalFrontendPagesAction;
use Capell\Frontend\Console\Commands\AfterInstallCommand;
use Capell\Frontend\Console\Commands\DiagnoseErrorPagesCommand;
use Capell\Frontend\Console\Commands\FlushFragmentCacheCommand;
use Capell\Frontend\Console\Commands\GenerateErrorPagesCommand;
use Capell\Frontend\Console\Commands\GenerateHtmlCommand;
use Capell\Frontend\Console\Commands\GenerateTailwindAssetsCommand;
use Capell\Frontend\Console\Commands\InstallCommand;
use Capell\Frontend\Console\Commands\InvalidateDueScheduledPublicationCachesCommand;
use Capell\Frontend\Console\Commands\UpgradeCommand;
use Capell\Frontend\Contracts\AdminAccessCheckerInterface;
use Capell\Frontend\Contracts\ApplicationNavigationResolver;
use Capell\Frontend\Contracts\AssetsRegistryInterface;
use Capell\Frontend\Contracts\Cache\TranslationCacheDependencyResolver;
use Capell\Frontend\Contracts\CacheBypassResolver;
use Capell\Frontend\Contracts\FontMimeTypeResolverInterface;
use Capell\Frontend\Contracts\Fragments\PublicFragmentReferenceCodec;
use Capell\Frontend\Contracts\Fragments\PublicFragmentUrlResolver;
use Capell\Frontend\Contracts\FrontendComponentContributor;
use Capell\Frontend\Contracts\FrontendComponentRegistryInterface;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Contracts\FrontendKernelInterface;
use Capell\Frontend\Contracts\FrontendResourcePlanRenderer;
use Capell\Frontend\Contracts\FrontendSettingsReaderInterface;
use Capell\Frontend\Contracts\HtmlMinifier;
use Capell\Frontend\Contracts\NullCacheBypassResolver;
use Capell\Frontend\Contracts\PublicRenderDataContributor;
use Capell\Frontend\Contracts\RenderedModelTracker;
use Capell\Frontend\Contracts\SettingsMigrationProviderInterface;
use Capell\Frontend\Contracts\SiteAccessExemptionContributor;
use Capell\Frontend\Contracts\SystemPageResolver;
use Capell\Frontend\Contracts\UrlSignatureVerifierInterface;
use Capell\Frontend\Data\Assets\FrontendResourceGroupData;
use Capell\Frontend\Data\PublicAssetIndexData;
use Capell\Frontend\Data\PublicAssetTileData;
use Capell\Frontend\Data\PublicBodyData;
use Capell\Frontend\Data\PublicHeadData;
use Capell\Frontend\Data\PublicHeaderData;
use Capell\Frontend\Data\PublicListItemData;
use Capell\Frontend\Data\PublicMainLayoutData;
use Capell\Frontend\Data\PublicMediaAssetData;
use Capell\Frontend\Data\PublicNeighborLinkData;
use Capell\Frontend\Data\PublicPageAssetData;
use Capell\Frontend\Data\PublicPageResultsContentData;
use Capell\Frontend\Enums\RenderHookLocation;
use Capell\Frontend\Filament\Settings\FrontendSettingsSchema;
use Capell\Frontend\Http\Middleware\DetectVisitorLanguage;
use Capell\Frontend\Http\Middleware\ETagMiddleware;
use Capell\Frontend\Http\Middleware\NullWorkspaceContextMiddleware;
use Capell\Frontend\Http\Middleware\PreventAuthenticatedFrontendRenderingWhenHtmlCacheable;
use Capell\Frontend\Http\Middleware\RefuseLivewireUpdatesWhileUnavailable;
use Capell\Frontend\Http\Middleware\RenderingStrategyMiddleware;
use Capell\Frontend\Http\Middleware\ResolveApplicationPageContext;
use Capell\Frontend\Http\Middleware\ResolveFrontendMiddleware;
use Capell\Frontend\Http\Middleware\ServeStaticMaintenancePage;
use Capell\Frontend\Http\View\PublicPageResultsViewComposer;
use Capell\Frontend\Http\View\RenderingStrategyViewComposer;
use Capell\Frontend\Listeners\OnFrontendContextResolved;
use Capell\Frontend\Listeners\PurgeCdnCacheOnPageRollbackSubscriber;
use Capell\Frontend\Settings\FrontendSettings;
use Capell\Frontend\Settings\FrontendSettingsMigrationProvider;
use Capell\Frontend\Settings\FrontendSettingsReader;
use Capell\Frontend\Support\Agent\AgentPublicRenderDataContributor;
use Capell\Frontend\Support\Agent\AgentSchemaRenderHook;
use Capell\Frontend\Support\Application\ApplicationAreaRegistry;
use Capell\Frontend\Support\Application\NullApplicationNavigationResolver;
use Capell\Frontend\Support\Assets\ActivityBeaconResourceContributor;
use Capell\Frontend\Support\Assets\ActivityBeaconScript;
use Capell\Frontend\Support\Assets\AgentBridgeResourceContributor;
use Capell\Frontend\Support\Assets\AssetOptimizationMiddleware;
use Capell\Frontend\Support\Assets\CoreFrontendRuntimeContributor;
use Capell\Frontend\Support\Assets\DefaultFrontendResourcePlanRenderer;
use Capell\Frontend\Support\Assets\FrontendAssetsService;
use Capell\Frontend\Support\Assets\FrontendPackageDependencyRegistry;
use Capell\Frontend\Support\Assets\FrontendResourceRegistry;
use Capell\Frontend\Support\Assets\FrontendViteInputRegistry;
use Capell\Frontend\Support\Assets\FrontendVitePluginRegistry;
use Capell\Frontend\Support\Assets\LivewireCsrfHydrationScript;
use Capell\Frontend\Support\Assets\LivewireStaleSnapshotReloadContributor;
use Capell\Frontend\Support\Assets\LivewireStaleSnapshotReloadScript;
use Capell\Frontend\Support\Assets\PublicFrontendAssetUrl;
use Capell\Frontend\Support\Assets\StylesheetRecoveryRenderer;
use Capell\Frontend\Support\Assets\ThemeMetaAssetContributor;
use Capell\Frontend\Support\Assets\ViteManifestReader;
use Capell\Frontend\Support\Blade\BuildAssetDirective;
use Capell\Frontend\Support\Blade\FrontendAssetDirective;
use Capell\Frontend\Support\Blade\WireNavigateDirective;
use Capell\Frontend\Support\Bootstrap\FrontendEventBootstrapper;
use Capell\Frontend\Support\Cache\CacheInvalidationDependencyRegistry;
use Capell\Frontend\Support\Cache\CacheInvalidationExecutor;
use Capell\Frontend\Support\Cache\CacheInvalidationRegistry;
use Capell\Frontend\Support\Cache\FragmentCache;
use Capell\Frontend\Support\Cache\FragmentCacheDirective;
use Capell\Frontend\Support\Cache\FrontendCachePolicy;
use Capell\Frontend\Support\Cache\PageCacheInvalidator;
use Capell\Frontend\Support\Cache\PageHydrator;
use Capell\Frontend\Support\Cache\PageListingCache;
use Capell\Frontend\Support\Cache\PageModelCache;
use Capell\Frontend\Support\Cache\PreChangeInvalidationSnapshots;
use Capell\Frontend\Support\Cache\PublicPageRenderDataCache;
use Capell\Frontend\Support\Cache\PublicRenderDataCacheDependencyRegistry;
use Capell\Frontend\Support\Cache\PublicUrlMissCache;
use Capell\Frontend\Support\Cache\RenderedModelChangeLog;
use Capell\Frontend\Support\Cache\RenderedModelChangeObserver;
use Capell\Frontend\Support\Cache\Resolvers\MediaTranslationCacheDependencyResolver;
use Capell\Frontend\Support\Cache\Resolvers\PageableTranslationCacheDependencyResolver;
use Capell\Frontend\Support\Cache\Resolvers\SiteTranslationCacheDependencyResolver;
use Capell\Frontend\Support\Cache\RetrievedModelRecorder;
use Capell\Frontend\Support\Cache\TranslationCacheDependencyRegistry;
use Capell\Frontend\Support\Components\FrontendComponentRegistrar;
use Capell\Frontend\Support\Components\FrontendComponentRegistry;
use Capell\Frontend\Support\Error\ErrorPageFallbackManifestStore;
use Capell\Frontend\Support\Error\ErrorPageManifestStore;
use Capell\Frontend\Support\Error\ErrorPagePathResolver;
use Capell\Frontend\Support\Error\ErrorPageRegenerationQueue;
use Capell\Frontend\Support\Error\ErrorPageRegenerationScope;
use Capell\Frontend\Support\Error\RedirectOldFileAddress;
use Capell\Frontend\Support\Font\FontMimeTypeResolver;
use Capell\Frontend\Support\Fragments\EncryptedPublicFragmentReferenceCodec;
use Capell\Frontend\Support\Fragments\FrontendInteractionTargetCapabilityContributor;
use Capell\Frontend\Support\Fragments\PublicFragmentUrlResolverRegistry;
use Capell\Frontend\Support\Html\HtmlMinifier as VokuHtmlMinifier;
use Capell\Frontend\Support\Kernel\FrontendKernel;
use Capell\Frontend\Support\Kernel\FrontendKernelSteps;
use Capell\Frontend\Support\Links\PublicRouteAliasRegistry;
use Capell\Frontend\Support\Loader\DefaultSystemPageResolver;
use Capell\Frontend\Support\Loader\NullRedirectResolver;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Capell\Frontend\Support\Locale\VisitorLanguageCookie;
use Capell\Frontend\Support\Logging\FrontendLogger;
use Capell\Frontend\Support\Maintenance\MaintenanceManifestStore;
use Capell\Frontend\Support\Maintenance\MaintenancePagePathResolver;
use Capell\Frontend\Support\Media\VideoPlayerAssets;
use Capell\Frontend\Support\ModelServing\CapturingRenderedModelTracker;
use Capell\Frontend\Support\Pagination\StatelessPaginationResolver;
use Capell\Frontend\Support\Privacy\PrivacyRuntimeRenderHook;
use Capell\Frontend\Support\Privacy\PrivacyRuntimeScript;
use Capell\Frontend\Support\Render\BladeFrontendResponseRenderer;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\Frontend\Support\Render\FrontendResponseRendererRegistry;
use Capell\Frontend\Support\Render\HeadMetadataRegistry;
use Capell\Frontend\Support\Render\LivewireFrontendResponseRenderer;
use Capell\Frontend\Support\Render\PublicBladeSourceGuard;
use Capell\Frontend\Support\Render\PublicRenderDataContributorRegistry;
use Capell\Frontend\Support\Render\PublicViewQueryGuard;
use Capell\Frontend\Support\Render\RenderHookFragmentRegistry;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\Renderables\RenderableDynamicDataRegistry;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Frontend\Support\Routing\LlmsTxtRouteRegistrar;
use Capell\Frontend\Support\Routing\ReservedFrontendDomainRegistry;
use Capell\Frontend\Support\Routing\ReservedFrontendPathRegistry;
use Capell\Frontend\Support\Routing\ReservedFrontendRequest;
use Capell\Frontend\Support\Routing\SiteUrlGenerator;
use Capell\Frontend\Support\Security\FilamentAdminAccessChecker;
use Capell\Frontend\Support\Security\FrontendUrlSignatureService;
use Capell\Frontend\Support\SiteAccess\SiteAccessExemptionRegistry;
use Capell\Frontend\Support\SlowPages\PageRequestSubject;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Frontend\Support\Static\StaticPageArtifactPathResolver;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Capell\Frontend\Support\Tailwind\TailwindAssetsGenerator;
use Capell\Frontend\Support\Themes\FrontendThemePreviewRenderer;
use Capell\Frontend\Support\Themes\ThemeTokenHeadCloseHook;
use Capell\Frontend\Support\View\ThemeChainResolver;
use Capell\Frontend\Support\View\ThemeViewRegistrar;
use Capell\Frontend\View\Components\Layout as FrontendLayout;
use Filament\Support\Icons\Heroicon;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\Repository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator as LaravelUrlGenerator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\FileViewFinder;
use Livewire\Livewire;
use Override;
use RuntimeException;
use Spatie\LaravelPackageTools\Package;

final class FrontendServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell-frontend';

    public static string $packageName = 'capell-app/frontend';

    public function packageRegistered(): void
    {
        $this->registerRenderedModelChanges();
        // After every provider has started, so a format the application sets in its own provider counts too.
        $this->app->booted(new FillPublicDateFormatAction);

        $this
            ->registerLoggingChannel()
            ->registerThemeRuntime();

        $this->app->singletonIf(
            CacheBypassResolver::class,
            NullCacheBypassResolver::class,
        );

        $this->app->singleton(
            UrlSignatureVerifierInterface::class,
            fn (): FrontendUrlSignatureService => new FrontendUrlSignatureService((string) config('app.key')),
        );
        $this->app->singleton(AssetsRegistryInterface::class, FrontendAssetsService::class);
        $this->app->singleton('capell.tailwind.generator', fn (Application $application): TailwindAssetsGenerator => new TailwindAssetsGenerator(
            $application->make(Filesystem::class),
        ));
        $this->app->alias('capell.tailwind.generator', TailwindAssetsGenerator::class);
        $this->app->singleton(FrontendComponentRegistryInterface::class, FrontendComponentRegistry::class);
        $this->app->bind(
            FrontendComponentRegistrar::class,
            fn (Application $application): FrontendComponentRegistrar => new FrontendComponentRegistrar(
                $application->tagged(FrontendComponentContributor::TAG),
                $application->make(RecordsExtensionContributionReceipt::class),
            ),
        );
        $this->app->singleton(PublicRouteAliasRegistry::class);
        $this->app->singleton(RenderableDynamicDataRegistry::class);
        $this->registerCoreFrontendComponents();
        $this->app->singleton(FrontendSettingsReaderInterface::class, FrontendSettingsReader::class);
        $this->app->singleton(SettingsMigrationProviderInterface::class, FrontendSettingsMigrationProvider::class);
        $this->app->singletonIf(MigrationFilesystemInterface::class, MigrationFilesystem::class);
        $this->app->singleton(FontMimeTypeResolverInterface::class, FontMimeTypeResolver::class);
        $this->app->scoped(HtmlMinifier::class, VokuHtmlMinifier::class);
        $this->app->singleton(PublicFragmentReferenceCodec::class, EncryptedPublicFragmentReferenceCodec::class);
        $this->app->scoped(ResolvePublicFragmentContentVersionAction::class);
        $this->app->scoped(
            PublicFragmentUrlResolverRegistry::class,
            fn (Application $application): PublicFragmentUrlResolverRegistry => new PublicFragmentUrlResolverRegistry(
                $application->tagged(PublicFragmentUrlResolver::TAG),
            ),
        );
        $this->app->scoped(FrontendInteractionTargetCapabilityContributor::class);
        $this->app->tag(
            FrontendInteractionTargetCapabilityContributor::class,
            InteractionTargetCapabilityContributor::TAG,
        );
        $this->app->tag(WarmCriticalFrontendPagesAction::class, RuntimeRefreshWarmer::TAG);
        $this->app->tag(StylesheetRecoveryRenderer::class, ProvidesCspHashSources::TAG);
        $this->app->tag(PageRequestSubject::class, NamesRequestSubject::TAG);
        $this->app->tag(LivewireStaleSnapshotReloadScript::class, ProvidesCspHashSources::TAG);
        $this->app->tag(LivewireCsrfHydrationScript::class, ProvidesCspHashSources::TAG);
        $this->app->tag(ActivityBeaconScript::class, ProvidesCspHashSources::TAG);
        $this->app->singletonIf(FrontendResourcePlanRenderer::class, DefaultFrontendResourcePlanRenderer::class);
        $this->app->singletonIf(RedirectResolver::class, NullRedirectResolver::class);
        $this->app->singletonIf(ApplicationNavigationResolver::class, NullApplicationNavigationResolver::class);
        $this->app->singletonIf(ApplicationAreaRegistry::class);
        $this->app->bind(DefaultSystemPageResolver::class);
        $this->app->tag(DefaultSystemPageResolver::class, SystemPageResolver::TAG);
        $this->app->singleton(MaintenanceManifestStore::class);
        $this->app->singleton(MaintenancePagePathResolver::class);
        $this->app->singleton(ErrorPageManifestStore::class);
        $this->app->singleton(ErrorPagePathResolver::class);
        $this->app->singleton(ErrorPageFallbackManifestStore::class);
        $this->app->scoped(ErrorPageRegenerationQueue::class);
        $this->app->scoped(ErrorPageRegenerationScope::class);
        $this->app->scoped(FrontendResponseRendererRegistry::class);
        $this->app->singleton(StatelessPaginationResolver::class);
        $this->app->scoped(PublicViewQueryGuard::class);
        $this->app->singleton(PublicBladeSourceGuard::class);
        $this->app->singleton(RenderHookRegistry::class);
        $this->app->singleton(HeadMetadataRegistry::class);
        $this->app->scoped(RenderHookFragmentRegistry::class);

        $orderingAudit = $this->app->make(ExtensionOrderingAudit::class);
        if (! $orderingAudit->hasSource(RenderHookRegistry::class)) {
            $orderingAudit->register(RenderHookRegistry::class, static function (): array {
                $diagnostics = [];
                $renderHookRegistry = resolve(RenderHookRegistry::class);

                foreach (RenderHookLocation::cases() as $location) {
                    array_push($diagnostics, ...$renderHookRegistry->orderingDiagnostics($location));
                }

                return $diagnostics;
            });
        }

        $this->app->singleton(FrontendHookRegistrar::class);
        $this->app->singleton(PrivacyRuntimeScript::class);
        $this->app->singleton(VideoPlayerAssets::class);
        $this->app->scoped(ThemeTokenHeadCloseHook::class);
        $this->app->singleton(FrontendEventBootstrapper::class);
        $this->app->singleton(ReservedFrontendPathRegistry::class);
        $this->app->singleton(ReservedFrontendDomainRegistry::class);
        $this->app->singleton(ReservedFrontendRequest::class);
        $this->app->singleton(FrontendLogger::class);
        $this->app->singleton(ThemePreviewRendererInterface::class, FrontendThemePreviewRenderer::class);
        $this->app->scoped(PublicFrontendAssetUrl::class);

        $this->registerAssetOptimizationBindings();
        $this->registerCacheInvalidationBindings();

        $this->registerFrontendContextBindings();

        $this->app->scoped(FrontendKernelInterface::class, fn (Application $app): FrontendKernelInterface => new FrontendKernel(
            $app->make(Pipeline::class),
            FrontendKernelSteps::configured(),
            $app->make(FrontendState::class),
        ));

        $this->app->singleton(ThemeViewRegistrar::class, function (Application $app): ThemeViewRegistrar {
            // 'view.finder' builds a new finder on every call; pages render with the one the view factory holds.
            $finder = $app->make(Factory::class)->getFinder();

            throw_unless($finder instanceof FileViewFinder, RuntimeException::class, 'The configured view finder must support theme namespaces.');

            return new ThemeViewRegistrar($finder, receipts: $app->make(RecordsExtensionContributionReceipt::class));
        });
        $this->app->singleton(ThemeChainResolver::class);
        $this->app->singleton(FrontendCachePolicy::class);
        $this->app->singleton(FrontendRouteMiddlewareRegistry::class);
        $this->app->singleton(
            SiteAccessExemptionRegistry::class,
            fn (Application $application): SiteAccessExemptionRegistry => new SiteAccessExemptionRegistry(
                $application->tagged(SiteAccessExemptionContributor::TAG),
            ),
        );
        $this->app->scoped(PageCacheInvalidator::class);
        $this->app->scoped(PreChangeInvalidationSnapshots::class);
        $this->app->alias(PageCacheInvalidator::class, 'capell.frontend.page-cache-invalidator');
        $this->app->scoped(PageListingCache::class);
        $this->app->scoped(PageModelCache::class);
        $this->app->scoped(PublicPageRenderDataCache::class);
        $this->app->scoped(RenderedModelChangeLog::class);
        $this->app->scoped(PageHydrator::class);
        $this->app->bind(PublicAssetIndexData::class, static fn (Application $app, array $props): PublicAssetIndexData => BuildPublicAssetIndexDataAction::run(...$props));
        $this->app->bind(PublicHeadData::class, static fn (Application $app, array $props): PublicHeadData => BuildPublicHeadDataAction::run(...$props));
        $this->app->bind(PublicMainLayoutData::class, static fn (Application $app, array $props): PublicMainLayoutData => BuildPublicMainLayoutDataAction::run(...$props));
        $this->app->bind(PublicBodyData::class, static fn (Application $app, array $props): PublicBodyData => BuildPublicBodyDataAction::run(...$props));
        $this->app->bind(PublicMediaAssetData::class, static fn (Application $app, array $props): PublicMediaAssetData => BuildPublicMediaAssetDataAction::run(...$props));
        $this->app->bind(PublicPageAssetData::class, static fn (Application $app, array $props): PublicPageAssetData => BuildPublicPageAssetDataAction::run(...$props));
        $this->app->bind(PublicPageResultsContentData::class, static fn (Application $app, array $props): PublicPageResultsContentData => BuildPublicPageResultsContentDataAction::run(...$props));
        $this->app->bind(PublicAssetTileData::class, static fn (Application $app, array $props): PublicAssetTileData => BuildPublicAssetTileDataAction::run(...$props));
        $this->app->bind(PublicListItemData::class, static fn (Application $app, array $props): PublicListItemData => BuildPublicListItemDataAction::run(...$props));
        $this->app->bind(PublicNeighborLinkData::class, static fn (Application $app, array $props): PublicNeighborLinkData => BuildPublicNeighborLinkDataAction::run(...$props));
        $this->app->bind(PublicHeaderData::class, static fn (): PublicHeaderData => BuildPublicHeaderDataAction::run());
        $this->app->singleton(StaticPageArtifactStore::class);
        $this->app->singleton(StaticPageArtifactPathResolver::class);
        $this->app->singleton(OnFrontendContextResolved::class);
        $this->app->scoped(ViteManifestReader::class);
        $this->app->singleton(FragmentCache::class, fn (Application $app): FragmentCache => new FragmentCache($app->make(Repository::class)));
        $this->app->alias(FragmentCache::class, 'capell-frontend.fragment-cache');
        $this->app->singleton(FrontendLocaleScope::class);
        $this->app->tag([
            ThemeViewRegistrar::class,
            FrontendLocaleScope::class,
        ], Resettable::TAG);

        $this->app->scoped(FragmentCacheDirective::class);
        $this->app->scoped(FrontendAssetDirective::class);
        $this->app->scoped(WireNavigateDirective::class);

        $this->callAfterResolving(
            FrontendResponseRendererRegistry::class,
            function (FrontendResponseRendererRegistry $registry): void {
                $registry->registerClass(FrontendRuntime::Blade, BladeFrontendResponseRenderer::class);
                $registry->registerClass(FrontendRuntime::Livewire, LivewireFrontendResponseRenderer::class);
            },
        );

        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->renderable(new RedirectOldFileAddress);
            }
        });

        $this->app->bind(LaravelUrlGenerator::class, function (Application $application): LaravelUrlGenerator {
            $routes = $application->make(Router::class)->getRoutes();
            $request = $application->make('request');

            if (config('capell-frontend.use_site_domain_for_urls', false)) {
                return new SiteUrlGenerator($routes, $request);
            }

            return new LaravelUrlGenerator($routes, $request);
        });
    }

    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasCommands([
                InstallCommand::class,
                UpgradeCommand::class,
                AfterInstallCommand::class,
                GenerateTailwindAssetsCommand::class,
                GenerateHtmlCommand::class,
                GenerateErrorPagesCommand::class,
                DiagnoseErrorPagesCommand::class,
                FlushFragmentCacheCommand::class,
                InvalidateDueScheduledPublicationCachesCommand::class,
            ])
            ->hasConfigFile()
            ->hasTranslations()
            ->hasRoute('agent')
            ->hasRoute('web')
            ->hasViews('capell');
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        // Cache services are unavailable until all providers have registered.
        $this->app->booted(static function (): void {
            RateLimiter::for(
                'capell-agent',
                static fn (Request $request) => Limit::perMinute(max(1, (int) config('capell.agent.rate_limit', 60)))
                    ->by($request->getHost() . '|' . $request->ip()),
            );
        });

        // Resolve optional integrations after provider boot and late installation,
        // including middleware groups already consumed by an existing route.
        $refreshFrontendRuntime = static function (): void {
            resolve(Router::class)->middlewareGroup(
                'capell-frontend',
                resolve(FrontendRouteMiddlewareRegistry::class)->all(),
            );
            resolve(FrontendEventBootstrapper::class)->refresh();
        };
        $this->app->booted($refreshFrontendRuntime);
        $this->app->make(Dispatcher::class)->listen(InstalledRuntimeRefreshed::class, $refreshFrontendRuntime);
        Blade::component(FrontendLayout::class, 'capell::layout');
        $this->registerMiddlewareAliases();
        $this->app->booting(function (): void {
            $this->app->make(ApplicationInstallation::class)->whenInstalled($this->registerErrorViewFallbackPath(...));
        });
    }

    #[Override]
    protected function bootInstalledPackage(): self
    {
        (new ApplyFrontendRouteReservationsAction(
            $this->app->make(ReservedFrontendPathRegistry::class),
            $this->app->make(ReservedFrontendDomainRegistry::class),
            $this->app->tagged(FrontendRouteReservationContributor::TAG),
        ))();

        return $this
            ->registerPublishCommands()
            ->registerTailwindAssets()
            ->registerAboutInfo()
            ->registerBladeComponents()
            ->registerBlazeOptimizedComponentViews()
            ->registerFrontendLivewireComponents()
            ->registerLivewireUpdateAvailabilityGuard()
            ->registerBladeDirectives()
            ->registerPaginateRoute()
            ->registerLlmsTxtRoutes()
            ->configureVite()
            ->registerSubscribers()
            ->bootstrapFrontendEvents()
            ->registerPublicViewQueryListener()
            ->registerPublicBladeSourceGuard()
            ->registerPublicUrlMissInvalidation()
            ->registerScheduledPublicationInvalidation()
            ->registerSettingsSchemas()
            ->registerAgentSchemaHook()
            ->registerVisitorLanguageDetection()
            ->registerViewComposers();
    }

    private function registerAgentSchemaHook(): self
    {
        $this->callAfterResolving(RenderHookRegistry::class, function (RenderHookRegistry $registry): void {
            $registry->registerExtension(RenderHookLocation::BodyEnd, resolve(AgentSchemaRenderHook::class));
        });

        return $this;
    }

    private function registerVisitorLanguageDetection(): self
    {
        VisitorLanguageCookie::exemptFromEncryption();

        // Registered unconditionally: reading the setting during boot would put a
        // settings query on every request, and the component itself is a no-op
        // unless detection is set to `banner`. The banner is a pure function of
        // host + path (every site language is rendered, the client picks one), so
        // it is safe to bake into the shared HTML cache entry.
        $this->callAfterResolving(RenderHookRegistry::class, function (RenderHookRegistry $registry): void {
            $registry->registerView(
                RenderHookLocation::BodyEnd,
                'capell::components.language-suggestion-banner',
                priority: 90,
            );
        });

        return $this;
    }

    private function registerAssetOptimizationBindings(): void
    {
        $this->app->singleton(FrontendResourceRegistry::class);
        $this->app->tag([AgentPublicRenderDataContributor::class], PublicRenderDataContributor::TAG);
        $this->app->scoped(
            PublicRenderDataContributorRegistry::class,
            fn (Application $application): PublicRenderDataContributorRegistry => new PublicRenderDataContributorRegistry(
                $application->tagged(PublicRenderDataContributor::TAG),
                $application->make(ExtensionContributionReceiptRegistry::class),
            ),
        );
        $this->app->singleton(FrontendPackageDependencyRegistry::class);
        $this->app->singleton(FrontendViteInputRegistry::class);
        $this->app->singleton(FrontendVitePluginRegistry::class);
        $this->app->scoped('capell.frontend.resource-group-options', fn (Application $application): callable => static fn (): array => collect($application->make(FrontendResourceRegistry::class)->all())
            ->mapWithKeys(fn (FrontendResourceGroupData $group, string $key): array => [
                $key => $group->label,
            ])
            ->all());
        $this->app->scoped('capell.frontend.page-resource-diagnostics', fn (): callable => BuildPageFrontendResourceDiagnosticsAction::run(...));
        $this->app->scoped('capell.frontend.resource-debug-overlay-payload', fn (): callable => BuildFrontendResourceDebugOverlayPayloadAction::run(...));
        $this->app->scoped(ThemeMetaAssetContributor::class);
        $this->app->tag([AgentBridgeResourceContributor::class, ActivityBeaconResourceContributor::class, LivewireStaleSnapshotReloadContributor::class, CoreFrontendRuntimeContributor::class, ThemeMetaAssetContributor::class], FrontendResourceContributor::TAG);
    }

    private function registerCacheInvalidationBindings(): void
    {
        $this->app->singleton(CacheInvalidationDependencyRegistry::class);
        // A stored key counts the patterns its process knows. A process that only reads has to know them too,
        // or a save elsewhere clears another key and the old page stays.
        $this->callAfterResolving(CapellCacheManager::class, static function (CapellCacheManager $cache): void {
            foreach (CacheInvalidationDependencyRegistry::builtInPatterns() as $pattern) {
                $cache->registerCacheInvalidationPattern($pattern);
            }
        });
        $this->app->singleton(PublicRenderDataCacheDependencyRegistry::class);
        $this->app->scoped(CacheInvalidationExecutor::class);
        $this->app->scoped(PageableTranslationCacheDependencyResolver::class);
        $this->app->scoped(MediaTranslationCacheDependencyResolver::class);
        $this->app->scoped(SiteTranslationCacheDependencyResolver::class);
        $this->app->tag([
            PageableTranslationCacheDependencyResolver::class,
            MediaTranslationCacheDependencyResolver::class,
            SiteTranslationCacheDependencyResolver::class,
        ], TranslationCacheDependencyResolver::TAG);
        $this->app->scoped(
            TranslationCacheDependencyRegistry::class,
            fn (Application $app): TranslationCacheDependencyRegistry => new TranslationCacheDependencyRegistry(
                TaggedProviderRegistry::tagged($app, TranslationCacheDependencyResolver::TAG),
            ),
        );
        $this->app->scoped(CacheInvalidationRegistry::class);
    }

    /**
     * Registered here, not while booting: a package that clears stored pages on
     * the same model events boots later, and a stored render must already count
     * as old when a visitor asks for the page it cleared.
     */
    private function registerRenderedModelChanges(): void
    {
        $recorder = new RetrievedModelRecorder;
        $this->app->instance(RetrievedModelRecorder::class, $recorder);

        Event::listen('eloquent.retrieved: *', static function (string $eventName, array $payload) use ($recorder): void {
            if (($payload[0] ?? null) instanceof Model) {
                $recorder->retrieved($payload[0]);
            }
        });
        Event::listen(['eloquent.updated: *', 'eloquent.deleted: *'], RenderedModelChangeObserver::changed(...));
        Event::listen('eloquent.restored: *', RenderedModelChangeObserver::restored(...));
    }

    private function registerFrontendContextBindings(): void
    {
        $this->app->singleton(AdminAccessCheckerInterface::class, FilamentAdminAccessChecker::class);
        $this->app->scoped(FrontendState::class, fn (): FrontendState => new FrontendState);
        $this->app->scoped(FrontendContextReader::class, fn (Application $app): FrontendState => $app->make(FrontendState::class));
        $this->app->scopedIf(RenderedModelTracker::class, fn (): RenderedModelTracker => new CapturingRenderedModelTracker);
        $this->app->alias(RenderedModelTracker::class, 'capell.frontend.retrieved-model-store');
        $this->app->scoped(
            'capell.frontend.layout-container-width-resolver',
            fn (): callable => GetLayoutContainerWidthAction::run(...),
        );

        $this->registerDefaultReservedFrontendPaths();
        $this->registerDefaultReservedFrontendDomains();
    }

    /**
     * Laravel resolves `errors::{code}` by mapping every entry in
     * `config('view.paths')` to `{path}/errors` (see
     * Illuminate\Foundation\Exceptions\RegisterErrorViewPaths), re-reading it
     * fresh on every exception render. Appending this package's views here
     * makes packages/frontend/resources/views/errors the default branded
     * 401/403/404/419/429/500/503 pages for every Capell site, so consuming
     * apps (capell-app included) no longer need their own copies.
     */
    private function registerErrorViewFallbackPath(): void
    {
        $frontendViews = __DIR__ . '/../../resources/views';

        if (! is_dir($frontendViews)) {
            return;
        }

        config(['view.paths' => [
            ...config('view.paths', []),
            $frontendViews,
        ]]);
    }

    private function registerMiddlewareAliases(): self
    {
        Route::aliasMiddleware('frontend.etag', ETagMiddleware::class);
        Route::aliasMiddleware('frontend.asset-optimization', AssetOptimizationMiddleware::class);
        Route::aliasMiddleware('frontend.anonymous_cacheable_render', PreventAuthenticatedFrontendRenderingWhenHtmlCacheable::class);
        Route::aliasMiddleware('frontend.rendering_strategy', RenderingStrategyMiddleware::class);
        Route::aliasMiddleware('frontend.language_detect', DetectVisitorLanguage::class);
        Route::aliasMiddleware('frontend.resolve', ResolveFrontendMiddleware::class);
        Route::aliasMiddleware('frontend.application', ResolveApplicationPageContext::class);
        Route::aliasMiddleware('frontend.maintenance', ServeStaticMaintenancePage::class);
        // Laravel signs this cookie and never encrypts it; decrypting would empty it before that middleware reads it.
        EncryptCookies::except('laravel_maintenance');
        Route::aliasMiddleware('workspace.context', NullWorkspaceContextMiddleware::class);

        return $this;
    }

    private function registerPaginateRoute(): self
    {
        $this->loadTranslationsFrom(
            base_path('vendor/michaloravec/laravel-paginateroute/resources/lang'),
            'paginateroute',
        );

        return $this;
    }

    /** Public component updates are replayed through the lockdown and maintenance guard of the page that rendered them. */
    private function registerLivewireUpdateAvailabilityGuard(): self
    {
        Livewire::addPersistentMiddleware([RefuseLivewireUpdatesWhileUnavailable::class]);

        return $this;
    }

    private function registerFrontendLivewireComponents(): self
    {
        return $this->registerLivewireComponentDefinitions($this->app
            ->make(FrontendComponentRegistrar::class)
            ->livewireComponents(), [
                'namespace' => 'capell',
                'classNamespace' => 'Capell\\Frontend\\Livewire',
                'classPath' => __DIR__ . '/../Livewire',
                'classViewPath' => __DIR__ . '/../../resources/views/livewire',
            ]);
    }

    private function registerBladeComponents(): self
    {
        $this->app->make(FrontendComponentRegistrar::class)->registerBladeComponents();

        return $this;
    }

    private function registerBlazeOptimizedComponentViews(): self
    {
        return $this->registerBlazeOptimizedViews([
            __DIR__ . '/../../resources/views/components/layout/index.blade.php',
        ]);
    }

    private function configureVite(): self
    {
        if (class_exists(Vite::class) && config('capell-frontend.public_aggressive_prefetch', false)) {
            Vite::useAggressivePrefetching();
        }

        return $this;
    }

    private function registerPublishCommands(): self
    {
        // Publish under both the Capell-specific tag and Laravel's conventional
        // `laravel-assets` group, so `php artisan vendor:publish --tag=laravel-assets`
        // (the standard skeleton post-update-cmd / deploy hook) also republishes
        // the prebuilt capell-frontend assets alongside framework + Filament assets.
        $this->publishes([
            $this->package->basePath('/../publishes/build') => public_path('vendor/capell-frontend'),
            $this->package->basePath('/../publishes/capell-logo.svg') => public_path('capell-logo.svg'),
        ], ['capell-frontend-assets', 'laravel-assets']);

        $this->publishes([
            $this->package->basePath('/../publishes/config/') => config_path(),
        ], 'capell-frontend-publish');

        return $this;
    }

    private function registerTailwindAssets(): self
    {
        $this->app->make(FinishedStylesheetRegistry::class)->register('resources/css/capell/frontend.css', dirname(__DIR__, 2) . '/publishes/styles/frontend.css');

        CapellCore::registerVendorAsset(
            VendorAssetData::tailwindImport('resources/css/capell-frontend.css', self::$packageName),
        );

        return $this;
    }

    /** Registered once every provider has booted, so routes that already own the paths keep them. */
    private function registerLlmsTxtRoutes(): self
    {
        $this->app->booted(LlmsTxtRouteRegistrar::register(...));

        return $this;
    }

    private function bootstrapFrontendEvents(): self
    {
        $this->app->make(FrontendEventBootstrapper::class)->boot();

        return $this;
    }

    private function registerPublicUrlMissInvalidation(): self
    {
        foreach ([Page::class, PageUrl::class] as $model) {
            foreach (['saved', 'deleted', 'restored'] as $event) {
                $model::{$event}(static function (): void {
                    PublicUrlMissCache::invalidate();
                });
            }
        }

        return $this;
    }

    private function registerSubscribers(): self
    {
        CapellCore::subscriberManager()->subscribe(PurgeCdnCacheOnPageRollbackSubscriber::class);

        return $this;
    }

    private function registerPublicBladeSourceGuard(): self
    {
        $guard = resolve(PublicBladeSourceGuard::class);
        $guard->registerRoot(dirname(__DIR__, 2) . '/resources/views');

        Blade::prepareStringsForCompilationUsing(
            static fn (string $source): string => $guard->inspect($source, Blade::getPath()),
        );

        return $this;
    }

    private function registerPublicViewQueryListener(): self
    {
        DB::listen(static function (QueryExecuted $event): void {
            LaravelContainer::getInstance()->make(PublicViewQueryGuard::class)->capture($event);
        });

        return $this;
    }

    private function registerThemeRuntime(): self
    {
        $this->callAfterResolving(LayoutViewRegistry::class, static function (LayoutViewRegistry $registry): void {
            $registry->registerMaster('capell::livewire.page.page', 'capell::livewire.page.page');
            $registry->registerLayout('capell::app', 'capell::app');
        });

        $this->callAfterResolving(
            RenderHookRegistry::class,
            function (): void {
                $receipts = $this->app->make(ExtensionContributionReceiptRegistry::class);
                $contexts = $receipts->providerContexts(self::class);
                // Direct provider registration may not retain manifest receipt contexts.
                $contexts = $contexts !== [] ? $contexts : [
                    ExtensionContributionReceiptContext::foundation(self::$packageName, 'frontend', self::class),
                ];
                $receipts->withContexts($contexts, function (): void {
                    $registrar = $this->app->make(FrontendHookRegistrar::class);
                    $registrar->contribute(
                        RenderHookLocation::HeadClose,
                        ThemeTokenHeadCloseHook::class,
                        owner: self::$packageName,
                        key: 'theme-token-css',
                    );

                    if ($this->app->make(ConsentSettings::class)->runtimeEnabled()) {
                        // After a consent manager's runtime (Privacy Center uses priority 1), which
                        // then wins, and before theme and widget scripts that ask for consent.
                        $registrar->contribute(
                            RenderHookLocation::HeadOpen,
                            PrivacyRuntimeRenderHook::class,
                            owner: self::$packageName,
                            key: 'privacy-runtime',
                            priority: 5,
                            cacheSafe: true,
                        );
                    }
                });
            },
        );

        return $this;
    }

    private function registerScheduledPublicationInvalidation(): self
    {
        $this->registerSchedule(function (Schedule $schedule): void {
            RunScheduledCommandInProcess::schedule($schedule, 'capell:invalidate-due-scheduled-publications')
                ->everyMinute()
                ->withoutOverlapping()
                ->onOneServer();
        });

        return $this;
    }

    private function registerSettingsSchemas(): self
    {
        $surface = $this->surface();

        $surface->settingsClass('frontend', FrontendSettings::class);
        $surface->settingsMetadata(new SettingsGroupMetadata(
            group: 'frontend',
            label: 'capell-admin::generic.frontend_settings',
            icon: Heroicon::OutlinedGlobeAlt,
            navigationGroup: 'settings',
            navigationSort: 92,
            packageName: self::$packageName,
        ));
        $surface->settingsSchema('frontend', FrontendSettingsSchema::class);

        return $this;
    }

    private function registerLoggingChannel(): self
    {
        $channels = config('logging.channels', []);

        if (! array_key_exists('capell', $channels)) {
            Config::set(
                'logging.channels.capell',
                [
                    'driver' => 'single',
                    'path' => storage_path('logs/capell.log'),
                    'level' => 'debug',
                ],
            );
        }

        return $this;
    }

    private function registerBladeDirectives(): self
    {
        Blade::directive('buildAssets', fn (string $expression) => resolve(BuildAssetDirective::class)->compile($expression));
        Blade::directive('cache', fn (string $expression) => resolve(FragmentCacheDirective::class)->compile($expression));
        Blade::directive('endcache', fn () => resolve(FragmentCacheDirective::class)->compileEnd());
        Blade::directive('frontendAsset', fn (string $expression): string => resolve(FrontendAssetDirective::class)->compile($expression));
        Blade::directive('wireNavigate', fn (): string => resolve(WireNavigateDirective::class)->compile());

        return $this;
    }

    private function registerViewComposers(): self
    {
        View::composer('capell::livewire.page.results', PublicPageResultsViewComposer::class);
        View::composer('capell::app', RenderingStrategyViewComposer::class);

        return $this;
    }

    private function registerCoreFrontendComponents(): void
    {
        $this->callAfterResolving(FrontendComponentRegistryInterface::class, function (FrontendComponentRegistryInterface $registry): void {
            $this->app->make(FrontendComponentRegistrar::class)->registerCoreComponents($registry);
        });
    }

    private function registerDefaultReservedFrontendPaths(): void
    {
        $registry = $this->app->make(ReservedFrontendPathRegistry::class);

        foreach (['admin', 'api', 'agent', 'install', 'livewire', 'storage', '_capell', '_clockwork', '_debugbar'] as $prefix) {
            $registry->reservePrefix($prefix);
        }

        foreach (array_filter((array) config('capell-frontend.route.reserved_prefixes', []), is_string(...)) as $prefix) {
            $registry->reservePrefix($prefix);
        }

        foreach (array_filter((array) config('capell-frontend.route.reserved_exact_paths', []), is_string(...)) as $path) {
            $registry->reserveExact($path);
        }
    }

    private function registerDefaultReservedFrontendDomains(): void
    {
        $registry = $this->app->make(ReservedFrontendDomainRegistry::class);

        foreach (array_filter((array) config('capell-frontend.route.reserved_domains', []), is_string(...)) as $domain) {
            $registry->reserve($domain);
        }
    }
}
