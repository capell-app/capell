<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support\Octane;

use Capell\Admin\Http\Middleware\ApplyAdminHeaderSettings;
use Capell\Admin\Support\Activity\ActivityResourceLinkRegistry;
use Capell\Admin\Support\AdminEventRegistry;
use Capell\Admin\Support\AdminEventRouter;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Admin\Support\AdminSurfaceContributionCache;
use Capell\Admin\Support\AdminSurfaceContributionRegistry;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Agent\AgentAdminToolInvocationService;
use Capell\Admin\Support\Agent\AgentAdminToolRegistry;
use Capell\Admin\Support\Bin\Bin;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\Admin\Support\Bridges\AdminBridgeRegistry;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\Dashboard\DashboardFilamentWidgetRegistry;
use Capell\Admin\Support\Dashboard\OverviewStatRegistry;
use Capell\Admin\Support\Editor\StoredHtml\StoredHtmlStateCast;
use Capell\Admin\Support\Extensions\ExtensionManagementSurfaceRegistry;
use Capell\Admin\Support\Extensions\ExtensionPageRegistry;
use Capell\Admin\Support\Extensions\ExtensionsPageActionRegistry;
use Capell\Admin\Support\ImportEntryRegistry;
use Capell\Admin\Support\Install\AdminPermissionSynchronizer;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Support\Livewire\ContainWidgetRenderFailure;
use Capell\Admin\Support\Livewire\SayWhyItFailed;
use Capell\Admin\Support\Livewire\StoppedSave;
use Capell\Admin\Support\Livewire\WaitBeforeChanging;
use Capell\Admin\Support\LivewireRouteComponentClass;
use Capell\Admin\Support\MarketingStudio\MarketingStudioActionRegistry;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationChannelRegistry;
use Capell\Admin\Support\Notifications\SelectionOutcome;
use Capell\Admin\Support\Pages\ResourcePageViewRegistry;
use Capell\Admin\Support\Panels\LatePanelRegistry;
use Capell\Admin\Support\Panels\LatePanels;
use Capell\Admin\Support\Reports\ReportRegistry;
use Capell\Admin\Support\Roles\HeldPermissionNames;
use Capell\Admin\Support\UserMenu\UserMenuItemRegistry;
use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Admin\Support\VoltRouteComponent;
use Capell\Admin\Support\Widgets\WidgetDiscovery;
use Capell\Admin\Support\Workspace\AdminWorkspaceRegistry;
use Capell\Core\Actions\DemoPackageAction;
use Capell\Core\Actions\Install\InstallDeveloperToolingAction;
use Capell\Core\Actions\RequirePackageAction;
use Capell\Core\Concerns\HasModelRelations;
use Capell\Core\EventSourcing\Rollback\RollbackValidatorRegistry;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\Models\Concerns\ExtensibleModel;
use Capell\Core\Models\ExtensionQuarantine;
use Capell\Core\Observers\VideoPosterObserver;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Capell\Core\Support\Activity\RootZoneTopLevelDomains;
use Capell\Core\Support\Assets\FinishedStylesheetRegistry;
use Capell\Core\Support\Assets\VendorAssetConditionRegistry;
use Capell\Core\Support\BlueprintSubjectRegistry;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\CacheDependencyRegistry;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Cache\UnfinishedClearings;
use Capell\Core\Support\Capabilities\CapabilityRegistry;
use Capell\Core\Support\CapellCoreManager;
use Capell\Core\Support\Components\ComponentRegistry;
use Capell\Core\Support\Console\StoredCommandList;
use Capell\Core\Support\ContentGraph\ContentGraphRegistry;
use Capell\Core\Support\Database\ConcurrencyErrors;
use Capell\Core\Support\Extensions\Deprecations;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\Extensions\ExtensionOrderingAudit;
use Capell\Core\Support\Health\HealthCheckRegistry;
use Capell\Core\Support\HostMonitor\SchedulerRunRecorder;
use Capell\Core\Support\Install\ApplicationInstallation;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\OutOfMemoryAdvice;
use Capell\Core\Support\Links\LinkableContentRegistry;
use Capell\Core\Support\Makers\MakerRegistry;
use Capell\Core\Support\Manifest\ManifestLoader;
use Capell\Core\Support\Marketplace\CommercialCatalogueStore;
use Capell\Core\Support\Marketplace\ExtensionCommercialPolicy;
use Capell\Core\Support\Marketplace\SignedPackageLicenceManifest;
use Capell\Core\Support\Media\MediaCompositionGuidanceRegistry;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Capell\Core\Support\Metrics\MetricEventRegistry;
use Capell\Core\Support\Metrics\MetricsManager;
use Capell\Core\Support\Migration\MigrationRootRegistry;
use Capell\Core\Support\Models\ModelInterceptorRegistry;
use Capell\Core\Support\OutboundEventRegistry;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\PackageRegistry\UnloadablePackages;
use Capell\Core\Support\Packages\ExtensionQuarantineGate;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\Permissions\AccessReadMemo;
use Capell\Core\Support\Permissions\AskedTogether;
use Capell\Core\Support\Presentation\PresentationPresetRegistry;
use Capell\Core\Support\Privacy\PrivacySubjectRegistry;
use Capell\Core\Support\PublicRead\PublicListingRegistry;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Core\Support\PublicRead\PublicReadWithdrawalSteps;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublicationReadinessRegistry;
use Capell\Core\Support\Publishing\ScheduledPublicationRegistry;
use Capell\Core\Support\Redirects\PageUrlRedirectHitRecorder;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\Core\Support\Reporting\SignalDispatchGuard;
use Capell\Core\Support\Runtime\RuntimeRolePackageManifest;
use Capell\Core\Support\Security\HtmlSanitizerProfileRegistry;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Core\Support\Security\SecurityWeaknessRegistry;
use Capell\Core\Support\Security\SiteOwnedHosts;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Core\Support\SiteAccess\SiteAccessPolicyRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecWrites;
use Capell\Core\Support\SlowPages\RequestMeter;
use Capell\Core\Support\Subscriber\SubscriberRegistry;
use Capell\Core\Support\TableName;
use Capell\Core\Support\Themes\LayoutViewRegistry;
use Capell\Core\Support\Themes\ThemeChromeRegistry;
use Capell\Core\Support\Themes\ThemeInstallDefaultsRegistry;
use Capell\Core\Support\Upgrade\UpgradeProcessProof;
use Capell\Core\ThemeStudio\Assets\ThemeTokenStore;
use Capell\Core\ThemeStudio\Discovery\LocalAppThemeDefinitionRepository;
use Capell\Core\ThemeStudio\Preview\ThemePreviewContext;
use Capell\Core\ThemeStudio\Theme\PagePresentationRegistry;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Core\ThemeStudio\Theme\WidgetPresentationRegistry;
use Capell\Frontend\Contracts\FrontendContextReader;
use Capell\Frontend\Support\Application\ApplicationAreaRegistry;
use Capell\Frontend\Support\Assets\DefaultFrontendResourcePlanRenderer;
use Capell\Frontend\Support\Assets\FrontendAssetsService;
use Capell\Frontend\Support\Assets\FrontendPackageDependencyRegistry;
use Capell\Frontend\Support\Assets\FrontendResourceRegistry;
use Capell\Frontend\Support\Assets\FrontendViteInputRegistry;
use Capell\Frontend\Support\Assets\FrontendVitePluginRegistry;
use Capell\Frontend\Support\Bootstrap\FrontendEventBootstrapper;
use Capell\Frontend\Support\Cache\CacheInvalidationDependencyRegistry;
use Capell\Frontend\Support\Cache\PublicRenderDataCacheDependencyRegistry;
use Capell\Frontend\Support\Components\FrontendComponentRegistry;
use Capell\Frontend\Support\Links\PublicRouteAliasRegistry;
use Capell\Frontend\Support\Locale\FrontendLocaleScope;
use Capell\Frontend\Support\Render\FrontendHookRegistrar;
use Capell\Frontend\Support\Render\HeadMetadataRegistry;
use Capell\Frontend\Support\Render\PublicBladeSourceGuard;
use Capell\Frontend\Support\Render\PublicRenderDataScope;
use Capell\Frontend\Support\Render\RenderHookRegistry;
use Capell\Frontend\Support\Renderables\RenderableDynamicDataRegistry;
use Capell\Frontend\Support\Routing\FrontendRouteMiddlewareRegistry;
use Capell\Frontend\Support\Routing\ReservedFrontendDomainRegistry;
use Capell\Frontend\Support\Routing\ReservedFrontendPathRegistry;
use Capell\Frontend\Support\Routing\ReservedFrontendRequest;
use Capell\Frontend\Support\State\FrontendState;
use Capell\Frontend\Support\Static\StaticPageArtifactStore;
use Capell\Frontend\Support\View\ThemeChainResolver;
use Capell\Frontend\Support\View\ThemeViewRegistrar;
use Capell\Marketplace\Support\ProcessMarketplaceComposerRunner;
use Capell\Marketplace\Support\ProcessMarketplaceComposerScriptRunner;
use Filament\PanelRegistry;
use InvalidArgumentException;

/**
 * Executable inventory of mutable Capell singleton state.
 *
 * Extension authors must keep registration-only state boot-immutable. State
 * derived from an operation belongs in a scoped binding, or in a Resettable
 * singleton tagged with Resettable::TAG. A singleton must never do both.
 */
final class SingletonLifetimeInventory
{
    /** @return array<string, string> */
    public static function dynamicBindingTargets(): array
    {
        return [
            CapellCoreManager::class => CapellCoreManager::class,
            ThemePreviewContext::class => ThemePreviewContext::class,
            FrontendContextReader::class => FrontendState::class,
            PanelRegistry::class => LatePanelRegistry::class,
        ];
    }

    /**
     * @return array<class-string, array{lifetime: SingletonLifetime, protection: 'boot'|'tagged'|'delegated', reason: non-empty-string}>
     */
    public static function mutableSingletons(): array
    {
        return [
            // Core boot registration state.
            FinishedStylesheetRegistry::class => self::boot('Packages register their finished stylesheets at boot; placing them only reads the registry.'),
            MigrationRootRegistry::class => self::boot('Companion packages register migration roots at boot; the registry is read-only afterwards.'),
            StoredCommandList::class => self::boot('The names of the package commands, read once from the package cache.'),
            CapellPackageRegistry::class => self::boot('Package manifests are discovered once and invalidated only by explicit package mutation.'),
            InstalledRuntimeLifecycle::class => self::boot('Provider activation belongs to application wiring and must survive request and job resets; failures are referenced weakly.'),
            UnloadablePackages::class => self::boot('Which packages this process runs without is settled while it starts, and stays so until it is reloaded.'),
            RuntimeRolePackageManifest::class => self::boot('The selected package graph and its lazy manifest cache are immutable process boot metadata.'),
            ModelInterceptorRegistry::class => self::boot('Model interceptors are package boot registrations.'),
            SubscriberRegistry::class => self::boot('Subscribers are package boot registrations.'),
            RenderableRegistry::class => self::boot('Renderable types are package boot registrations.'),
            LinkableContentRegistry::class => self::boot('Linkable content types are package boot registrations.'),
            ContentGraphRegistry::class => self::boot('Content graph nodes and edges are package boot registrations.'),
            MediaCompositionGuidanceRegistry::class => self::boot('Composition guidance definitions are package boot registrations.'),
            HealthCheckRegistry::class => self::boot('Operational health checks are package boot registrations; each execution is isolated in a child process.'),
            ThemeChromeRegistry::class => self::boot('Theme chrome definitions are package boot registrations.'),
            LayoutViewRegistry::class => self::boot('Trusted layout view selectors are package boot registrations.'),
            ThemeInstallDefaultsRegistry::class => self::boot('Theme install defaults are package boot registrations.'),
            ApplicationInstallation::class => self::boot('Whether Capell is installed belongs to the application, not to a request; a "no" is asked again after a minute, and the held-back boot registrations run once.'),
            InstallPatchRegistry::class => self::boot('Install patches are package boot registrations.'),
            ExtensionContributionReceiptRegistry::class => self::boot('Contribution receipts and boot contexts are package boot registrations.'),
            ExtensionOrderingAudit::class => self::boot('Ordering audit sources are package boot registrations and collect diagnostics from boot registries.'),
            Deprecations::class => self::boot('Deprecations are keyed by surface, so a worker holds at most one entry per deprecated surface; keeping them across requests lets the audit and doctor see boot-time uses.'),
            PresentationPresetRegistry::class => self::boot('Presentation presets are package boot registrations.'),
            PrivacySubjectRegistry::class => self::boot('Privacy exporters and erasers are package boot registrations or container tags discovered once; export and erase hold no request state.'),
            PublicationReadinessRegistry::class => self::boot('Publication readiness contributors are package boot registrations; explicit clear is reserved for test/runtime reset boundaries.'),
            PublicBladeSourceGuard::class => self::boot('Public view roots are registered by providers at boot; the guard only reads them afterwards.'),
            VendorAssetConditionRegistry::class => self::boot('Vendor asset conditions are package boot registrations.'),
            ThemeRegistry::class => self::boot('Themes are package boot registrations.'),
            PagePresentationRegistry::class => self::boot('Page presentation definitions are package boot registrations.'),
            WidgetPresentationRegistry::class => self::boot('Widget presentation definitions are package boot registrations.'),
            ThemeTokenStore::class => self::boot('Theme tokens are package boot registrations.'),
            RequestMeter::class => self::tagged('Holds the counts of the request being answered; it forgets them as the request ends, and the Octane flush clears what is left.'),
            SchedulerRunRecorder::class => self::tagged('Holds the tallies for the current scheduler minute only inside the scheduler process; the Octane flush clears them so a worker never carries a run into a request.'),
            CapellCoreManager::class => self::tagged('Boot registrations persist while the manager selectively flushes only operation-derived default-page state.'),
            ComponentRegistry::class => self::tagged('Boot component registrations and namespaces persist while discovered components and the cache-presence memo are selectively flushed.'),
            CommercialCatalogueStore::class => self::delegated('The package registry runtime flush clears the memoised catalogue so a catalogue stored by another worker is re-read and re-verified.'),
            SignedPackageLicenceManifest::class => self::delegated('The package registry runtime flush clears the memoised package licence classifications.'),
            ExtensionCommercialPolicy::class => self::delegated('The package registry runtime flush clears the catalogue, package licences and installed code identity.'),
            CapellCacheManager::class => self::delegated('The core manager flushes this per-operation in-memory cache and the namespace generation read with it, after each Octane operation and before each queued job.'),
            AfterSave::class => self::tagged('Cache work held for an open transaction goes with its commit or rollback, and what is left is dropped between operations.'),
            AccessReadMemo::class => self::tagged('Holds a counter of what can change an answer about access, the tables such answers depend on and open transactions by connection. Answers are kept on the request object with the counter they were given at, and every operation and queued job moves it on.'),
            UnfinishedClearings::class => self::tagged('Names only the rows of saves this process still has open; each goes at its commit or rollback, and the rest is dropped between operations.'),
            LockdownStore::class => self::tagged('Lockdown decisions are operation-derived and explicitly flushed.'),
            ExtensionQuarantineGate::class => self::tagged('The quarantined set is read once per boot cycle, forgotten on every quarantine write and flushed between operations.'),
            RollbackValidatorRegistry::class => self::boot('Rollback validators are package boot registrations.'),
            SettingsSchemaRegistry::class => self::boot('Settings schemas and metadata are package boot registrations.'),
            SiteAccessPolicyRegistry::class => self::boot('Site access policy providers are package boot registrations.'),
            PublicListingRegistry::class => self::boot('Record types that can stay out of lists are package registrations; answers are read per call, never cached.'),
            PublicPageReadEligibilityRegistry::class => self::boot('Public-read eligibility contributors are package registrations; decisions are read per call, never cached.'),
            PublicPageTextRegistry::class => self::boot("Packages that can hide a page's own text are package registrations; the answer is read per call, never cached."),
            PublicReadWithdrawalSteps::class => self::boot('Public-read withdrawal steps are package boot registrations; each run reads the affected site from its caller.'),
            MetricEventRegistry::class => self::boot('Metric event definitions are package boot registrations.'),
            MetricCollectorRegistry::class => self::boot('Metric collectors are package boot registrations.'),
            OutboundEventRegistry::class => self::boot('Outbound event definitions are package boot registrations, frozen on booted.'),
            HtmlSanitizerProfileRegistry::class => self::boot('Packages extend HTML sanitiser profiles at boot; resolved policies are derived from those registrations only.'),
            CapabilityRegistry::class => self::boot('Optional packages provide capability contracts at boot; consumers resolve a fresh provider per call.'),
            CacheDependencyRegistry::class => self::boot('Packages declare model cache dependencies at boot; Frontend reads them when a model changes.'),
            ScheduledPublicationRegistry::class => self::boot('Packages register scheduled-publication model classes at boot, frozen on booted and re-opened only during package installation.'),
            SecurityWeaknessRegistry::class => self::boot('Security weakness checks and remediations are package boot registrations, frozen on booted and re-opened only during package installation.'),
            BlueprintSubjectRegistry::class => self::boot('Blueprint subjects are package boot registrations, frozen on booted.'),
            MetricsManager::class => self::stateless('The manager delegates to the boot metric registry and event storage action.'),

            // Admin boot registration state.
            InstalledPanelRuntime::class => self::boot("Applied extender entries, package middleware contributions, route middleware snapshots, reconciled and refused routes belong to each panel bootstrap, held through weak panel and route keys; panels synchronised after boot are kept by id, for match-time route coverage; route ownership lives on each route, not here. The replayed rendering route and the rendering identities belong to one request and are forgotten on Livewire's flush-state."),
            LatePanels::class => self::boot('Whether the panels are made, and what waits for them, belongs to the start of the application. A server process makes them then, before its first request.'),
            LatePanelRegistry::class => self::boot('The panels are made once for each application and hold no request state.'),
            AgentAdminToolRegistry::class => self::boot('Admin agent tools are package boot registrations and resolve actor scope per invocation.'),
            AgentAdminToolInvocationService::class => self::stateless('The invocation service retains only readonly registries and cache-backed confirmation collaborators.'),
            Bin::class => self::boot('Which kinds of record the bin keeps, and what holds one back, are package boot registrations; records are read per call, never cached.'),
            ExtensionPageRegistry::class => self::boot('Extension pages are package boot registrations.'),
            AdminNotificationGroupRegistry::class => self::boot('Notification groups are package boot registrations.'),
            NotificationChannelRegistry::class => self::boot('Notification channels are package boot registrations; whether one is connected is asked each time.'),
            ActivityResourceLinkRegistry::class => self::boot('Activity resource links are package boot registrations.'),
            AdminSurfaceContributionRegistry::class => self::boot('Admin surfaces are package boot registrations.'),
            AdminSurfaceContributionCache::class => self::boot('Admin surface contributions are derived once from boot registrations and invalidated only by explicit registration changes.'),
            ReportRegistry::class => self::boot('Reports are package boot registrations.'),
            DashboardFilamentWidgetRegistry::class => self::boot('Dashboard widgets are package boot registrations.'),
            MarketingStudioActionRegistry::class => self::boot('Marketing actions are package boot registrations.'),
            UserMenuItemRegistry::class => self::boot('User menu definitions are package boot registrations; resolution is scoped.'),
            ResourcePageViewRegistry::class => self::boot('Host page view replacements are registered once in service provider boot and only read per request.'),
            OverviewStatRegistry::class => self::boot('Overview stats are package boot registrations.'),
            AdminBridgeRegistry::class => self::boot('Admin bridge contributions are package boot registrations.'),
            AdminRuntimeActivator::class => self::boot('Admin activation transitions once per worker and materializes only boot-lifetime registrations.'),
            ImportEntryRegistry::class => self::boot('Import entries are package boot registrations.'),
            ExtensionManagementSurfaceRegistry::class => self::boot('Extension management surfaces are package boot registrations.'),
            ExtensionsPageActionRegistry::class => self::boot('Extension page actions are package boot registrations.'),
            AdminEventRegistry::class => self::boot('Admin events are package boot registrations.'),
            CapellAdminManager::class => self::boot('The manager delegates to boot registries and does not retain operation payloads.'),
            WidgetDiscovery::class => self::boot('Widget sources and authoritative widget definitions are discovered from package boot registrations.'),
            AdminEventRouter::class => self::boot('The router reads the boot-lifetime admin event registry and does not retain operation payloads.'),
            AdminBridgeRegistrar::class => self::boot('The registrar delegates only to boot-lifetime bridge and settings registries.'),
            AdminWorkspaceRegistry::class => self::boot('Workspace definitions are package boot registrations; actor-specific resolution is computed from the boot definitions.'),
            AdminZoneRegistry::class => self::boot('Admin zone contributions are package boot registrations; request resolution is computed from the boot definitions.'),
            AdminPermissionSynchronizer::class => self::stateless('The synchronizer retains collaborators but no operation-derived values.'),

            // Frontend boot registration state and one reset participant.
            FrontendAssetsService::class => self::boot('Asset declarations are package boot registrations.'),
            FrontendEventBootstrapper::class => self::boot('Event listener and observer registration marks are package boot state.'),
            FrontendComponentRegistry::class => self::boot('Frontend components are package boot registrations.'),
            PublicRouteAliasRegistry::class => self::boot('Public route aliases are package boot registrations.'),
            RenderableDynamicDataRegistry::class => self::boot('Dynamic data resolvers are package boot registrations.'),
            RenderHookRegistry::class => self::boot('Render hooks are package boot registrations.'),
            HeadMetadataRegistry::class => self::boot('Default head metadata contributions are package boot registrations.'),
            ReservedFrontendPathRegistry::class => self::boot('Reserved paths are package boot registrations.'),
            ReservedFrontendDomainRegistry::class => self::boot('Reserved domains are package boot registrations.'),
            ThemeViewRegistrar::class => self::tagged('View finder namespace hints are restored after every operation.'),
            FrontendLocaleScope::class => self::tagged('The incoming application and Carbon locale are captured for the served site language and restored after every operation.'),
            FrontendRouteMiddlewareRegistry::class => self::boot('Route middleware declarations are package boot registrations.'),
            ApplicationAreaRegistry::class => self::boot('Application areas are host and package boot registrations.'),
            FrontendResourceRegistry::class => self::boot('Frontend resources are package boot registrations.'),
            FrontendPackageDependencyRegistry::class => self::boot('Frontend package dependencies are package boot registrations.'),
            FrontendViteInputRegistry::class => self::boot('Vite inputs are package boot registrations.'),
            FrontendVitePluginRegistry::class => self::boot('Vite plugins are package boot registrations.'),
            CacheInvalidationDependencyRegistry::class => self::boot('Invalidation dependencies are package boot registrations.'),
            PublicRenderDataCacheDependencyRegistry::class => self::boot('Public render-data cache dependencies are package boot registrations.'),
            DefaultFrontendResourcePlanRenderer::class => self::stateless('The renderer retains collaborators but no operation-derived values.'),
            FrontendHookRegistrar::class => self::boot('The registrar delegates only to the boot-lifetime render hook registry.'),
            ReservedFrontendRequest::class => self::boot('The predicate reads boot-lifetime reserved path and domain registries.'),
            ThemeChainResolver::class => self::boot('Theme-chain inputs are package and theme boot metadata.'),

            // Marketplace boot process state.
            ProcessMarketplaceComposerRunner::class => self::stateless('The runner retains only readonly collaborators; its one mutable field is the suffix list inside Symfony ExecutableFinder, which Capell never sets.'),
            ProcessMarketplaceComposerScriptRunner::class => self::stateless('The script runner retains only readonly collaborators; its one mutable field is the suffix list inside Symfony ExecutableFinder, which Capell never sets.'),

            // Core wrappers around boot registries or stateless collaborators.
            EventSourcedRegistry::class => self::boot('Event-sourced model definitions are package boot registrations.'),
            MakerRegistry::class => self::boot('Maker definitions are package boot registrations.'),
            PackageSurfaceRegistrar::class => self::boot('The registrar delegates only to boot-lifetime package surface registries.'),
            LocalAppThemeDefinitionRepository::class => self::stateless('The repository retains filesystem collaborators but no operation-derived values.'),
        ];
    }

    /** @return array<string, non-empty-string> */
    public static function mutableStaticState(): array
    {
        return [
            SiteOwnedHosts::class => 'Site-domain answers live in a WeakMap keyed by the request object and are dropped by the tagged per-operation reset, which also runs before every queued job because a worker keeps one request object for all of them.',
            StoppedSave::class => 'The component whose save the database stopped is held only while handle() runs and cleared in finally before every return, retry and throw, so nothing outlives a form update or crosses requests.',
            WaitBeforeChanging::class => 'A count of the form updates that are running, raised before one starts and lowered in finally. It names no request, person or record.',
            SayWhyItFailed::class => 'The method a component runs is held in a WeakMap keyed by that component and dropped when the call ends. How deep each connection was and whether something was committed start empty with every call, so nothing answers for another request.',
            SelectionOutcome::class => 'What became of each record of a selection, in a WeakMap keyed by the action object of the request, so an entry goes with that action.',
            VideoPosterObserver::class => 'A flag raised only around one delete inside purge() and lowered in finally. It names no request, person or record.',
            ConcurrencyErrors::class => 'A nesting counter, raised only inside whileTriedAgain() and lowered in finally. It names no request, person or record.',
            AccountQuestionMemo::class => 'The only static is a counter that goes up at every database write, commit, rollback and queued job, and holds no answer. Answers are kept on the request object under the ids of the people asked about, so the next request starts empty; a counter carried over can only make an answer be asked again, never reused.',
            MediaReviewGuard::class => 'The records made in this request that pictures are being added to, set only inside forNewRecord(), which restores the previous list in finally.',
            PageReviewGuard::class => 'The record whose dates an authorised publication change is writing, set only inside duringTransition(), which restores the previous value in finally, so nothing outlives the write or crosses requests.',
            SignalDispatchGuard::class => 'Weak application and fibre keys isolate in-flight reporting; finally releases completed dispatches without retaining request containers.',
            HasModelRelations::class => 'This trait provides a deliberate boot registry shared by every operation.',
            ActivityMaintenanceLock::class => 'The still-held check is set only while run() holds the lock and cleared before it returns or throws, so nothing outlives a rollup or prune or crosses requests.',
            AskedTogether::class => 'The rows of a list and what was asked about them, in a WeakMap keyed by the records that list read, so an entry goes with its records. Each question names the person, the site and the right, so nothing answers for another person or request.',
            PageTreeLock::class => 'Connections whose change to the page tree is in progress, held weakly by the connection object. An entry is set only while run() holds the row lock and removed in finally, so nothing outlives a change or crosses requests.',
            PublicRenderDataScope::class => 'Render-local data set only inside during(), which restores the previous value in finally, so nothing outlives a public render or crosses requests.',
            StaticPageArtifactStore::class => 'Ownership lock files this process holds, set only while their flock is held and removed in finally, so a nested write re-enters its own lock and nothing outlives the write.',
            ApplyAdminHeaderSettings::class => 'Keyed weakly by the panel object: the global search provider class and position the panel was built with, captured on its first request before any header setting changes them. The value comes from panel configuration alone, never from a request, tenant or user, and a rebuilt panel starts afresh, so one request never answers for another.',
            ContainWidgetRenderFailure::class => 'Failed widgets and the method each widget is running are held in WeakMaps keyed by the Livewire component object, so an entry goes with its component at the end of the request; the render depth is incremented and decremented in finally. Livewire flush-state clears all three, so nothing carries from one request, tenant or user to the next.',
            HeldPermissionNames::class => 'The names of the permissions a role holds, in a WeakMap keyed by the collection of permissions they were read from, so an entry goes with that collection and a role loaded again is read again.',
            StoredHtmlStateCast::class => 'The text a rich text box wrote last, held in a WeakMap keyed by the form field object, so an entry goes with its form at the end of the request. A field never reads what another field wrote.',
            LivewireRouteComponentClass::class => 'Caches the class name of a compiled Livewire route component by its source path, so a process stops redeclaring the same anonymous class. An entry is reused only while the class is still declared and the source and compiled file modification times are unchanged; the name depends on that file alone, never on a request, tenant or user, so it carries no operation data and a changed file is recompiled.',
            VoltRouteComponent::class => 'Caches the class name of a Volt route component by its source path, so a process stops redeclaring the same anonymous class. An entry is reused only while the source file modification time is unchanged; the name depends on that file alone, never on a request, tenant or user, so it carries no operation data.',
            SiteSpecWrites::class => 'A flag raised only around one apply or plan inside overChanges(), which restores the previous value in finally. It names no request, person, site or record.',
            TableName::class => 'Holds the config repository of the current container only, behind a weak reference; a different container, or a rebind of config on that container, replaces it before the next read, and every value is still read live from it, so nothing from one request answers for another.',
            UpgradeProcessProof::class => 'The open lock files of upgrades that this process runs, by the random token of each lock. An entry must outlive the object that took it, as the file tells other processes that the upgrade still works; the end of the upgrade closes it and takes it out. It names no request, person, site or record.',
            PageUrlRedirectHitRecorder::class => 'The daily-table-exists flag is set only after the table is seen and a missing table is checked again on the next hit; it holds no operation data and only skips a repeated schema lookup for the process lifetime.',
            ExtensionQuarantine::class => 'The missing-table flag only suppresses repeated warnings for the process lifetime and carries no operation data.',
            ExtensibleModel::class => 'Extension fillable and cast declarations are deliberate model boot registries.',
            ManifestLoader::class => 'Registered manifest autoload paths are process boot metadata and prevent duplicate Composer loaders.',
            DemoPackageAction::class => 'The static process factory is a test-only override with an explicit reset API; production operations never populate it.',
            InstallDeveloperToolingAction::class => 'Static collaborators and paths are test-only overrides with explicit reset APIs; production operations never populate them.',
            OutOfMemoryAdvice::class => 'The closing words of the install command, set when it starts and cleared in finally when it ends. They name the command to run again, and nothing outside capell:install sets them.',
            RequirePackageAction::class => 'The static process factory is a test-only override with an explicit reset API; production operations never populate it.',
            RootZoneTopLevelDomains::class => 'Keyed by the path of the bundled, read-only root zone file: the parsed list, or the time to retry a file that failed to load. Neither depends on a request, tenant or user, so one request never answers for another. The once-an-hour report throttle lives in the cache, not in a static.',
        ];
    }

    /** @return array{lifetime: SingletonLifetime, protection: 'boot', reason: non-empty-string} */
    private static function boot(string $reason): array
    {
        throw_if($reason === '', InvalidArgumentException::class, 'A singleton lifetime classification requires a reason.');

        return ['lifetime' => SingletonLifetime::BootImmutable, 'protection' => 'boot', 'reason' => $reason];
    }

    /** @return array{lifetime: SingletonLifetime, protection: 'tagged', reason: non-empty-string} */
    private static function tagged(string $reason): array
    {
        throw_if($reason === '', InvalidArgumentException::class, 'A singleton lifetime classification requires a reason.');

        return ['lifetime' => SingletonLifetime::RequestMutable, 'protection' => 'tagged', 'reason' => $reason];
    }

    /** @return array{lifetime: SingletonLifetime, protection: 'delegated', reason: non-empty-string} */
    private static function delegated(string $reason): array
    {
        throw_if($reason === '', InvalidArgumentException::class, 'A singleton lifetime classification requires a reason.');

        return ['lifetime' => SingletonLifetime::RequestMutable, 'protection' => 'delegated', 'reason' => $reason];
    }

    /** @return array{lifetime: SingletonLifetime, protection: 'boot', reason: non-empty-string} */
    private static function stateless(string $reason): array
    {
        throw_if($reason === '', InvalidArgumentException::class, 'A singleton lifetime classification requires a reason.');

        return ['lifetime' => SingletonLifetime::Stateless, 'protection' => 'boot', 'reason' => $reason];
    }
}
