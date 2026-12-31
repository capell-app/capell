<?php

declare(strict_types=1);

namespace Capell\Core\Providers;

use BackedEnum;
use Capell\Core\Actions\BladeComponentFacadeResolver;
use Capell\Core\Actions\ConfigureMailMarkdownComponentsAction;
use Capell\Core\Actions\ConfigureMailMarkdownLogoAction;
use Capell\Core\Actions\Diagnostics\DispatchQueueHeartbeatsAction;
use Capell\Core\Actions\HostMonitor\ApplyDeferrableTasksAction;
use Capell\Core\Actions\HostMonitor\CatchUpDeferredTasksAction;
use Capell\Core\Actions\HostMonitor\PruneHostLoadRollupsAction;
use Capell\Core\Actions\HostMonitor\RecordHostSampleAction;
use Capell\Core\Actions\HostMonitor\RollUpHostLoadAction;
use Capell\Core\Actions\Notifications\StoreNotificationDataAsJsonAction;
use Capell\Core\Actions\RegisterModelMorphMapAction;
use Capell\Core\Actions\ResolvePublicPageableMorphTypesAction;
use Capell\Core\Actions\Translations\HydratePageLanguagesAction;
use Capell\Core\Console\Commands\ActivateThemeCommand;
use Capell\Core\Console\Commands\AdoptTableCommand;
use Capell\Core\Console\Commands\AgentDoctorCommand;
use Capell\Core\Console\Commands\AgentSchemaVerifyCommand;
use Capell\Core\Console\Commands\AuditSiteDomainOriginsCommand;
use Capell\Core\Console\Commands\AuditStoredMediaUploadsCommand;
use Capell\Core\Console\Commands\BackupHealthCommand;
use Capell\Core\Console\Commands\CacheComponentsCommand;
use Capell\Core\Console\Commands\ClearComponentsCacheCommand;
use Capell\Core\Console\Commands\CloudBootstrapCommand;
use Capell\Core\Console\Commands\CoreFakerCommand;
use Capell\Core\Console\Commands\CreateBackupCommand;
use Capell\Core\Console\Commands\DeleteMigrationsCommand;
use Capell\Core\Console\Commands\DoctorCommand;
use Capell\Core\Console\Commands\ExportSiteSpecCommand;
use Capell\Core\Console\Commands\ExtensionAuditCommand;
use Capell\Core\Console\Commands\ExtensionPlaygroundCommand;
use Capell\Core\Console\Commands\FakerCommand;
use Capell\Core\Console\Commands\HashExtensionContentsCommand;
use Capell\Core\Console\Commands\HealthCheckCommand;
use Capell\Core\Console\Commands\HealthCommand;
use Capell\Core\Console\Commands\HealthProbeCommand;
use Capell\Core\Console\Commands\ImportMarketplaceReceiptsCommand;
use Capell\Core\Console\Commands\ImportSiteSpecCommand;
use Capell\Core\Console\Commands\InitializeScreenshotRecordStateFixtureCommand;
use Capell\Core\Console\Commands\InstallCommand;
use Capell\Core\Console\Commands\InstallExtensionCommand;
use Capell\Core\Console\Commands\InstallStepCommand;
use Capell\Core\Console\Commands\MakeActionCommand;
use Capell\Core\Console\Commands\MakeBlueprintCommand;
use Capell\Core\Console\Commands\MakeCommand;
use Capell\Core\Console\Commands\MakeDataCommand;
use Capell\Core\Console\Commands\MakeExtenderCommand;
use Capell\Core\Console\Commands\MakeExtensionCommand;
use Capell\Core\Console\Commands\MakeLayoutCommand;
use Capell\Core\Console\Commands\MakePageTypeCommand;
use Capell\Core\Console\Commands\MakeSchemaCommand;
use Capell\Core\Console\Commands\MakeThemeCommand;
use Capell\Core\Console\Commands\PackageCacheCommand;
use Capell\Core\Console\Commands\PackageClearCacheCommand;
use Capell\Core\Console\Commands\PackageLintCommand;
use Capell\Core\Console\Commands\PruneActivityBucketsCommand;
use Capell\Core\Console\Commands\PruneActivityVisitorsCommand;
use Capell\Core\Console\Commands\PruneBackupsCommand;
use Capell\Core\Console\Commands\PruneEditorScratchDraftsCommand;
use Capell\Core\Console\Commands\PruneMetricDailyRollupsCommand;
use Capell\Core\Console\Commands\PublishComponentsCommand;
use Capell\Core\Console\Commands\PublishExtensionFilesCommand;
use Capell\Core\Console\Commands\PublishMigrationsCommand;
use Capell\Core\Console\Commands\PurgeSoftDeletedMediaCommand;
use Capell\Core\Console\Commands\ReconcilePublicReadProjectionsCommand;
use Capell\Core\Console\Commands\ReconcileSitePublicationMilestonesCommand;
use Capell\Core\Console\Commands\ReleaseExtensionQuarantineCommand;
use Capell\Core\Console\Commands\RepairLinkedVideoMediaCommand;
use Capell\Core\Console\Commands\RepairPageTreeCommand;
use Capell\Core\Console\Commands\ReplayInboundWebhookEventCommand;
use Capell\Core\Console\Commands\RestoreBackupCommand;
use Capell\Core\Console\Commands\RollbackCommand;
use Capell\Core\Console\Commands\RollupActivityMetricsCommand;
use Capell\Core\Console\Commands\RollupMetricEventsCommand;
use Capell\Core\Console\Commands\RuntimeRefreshCommand;
use Capell\Core\Console\Commands\SecurityRefreshNodeCommand;
use Capell\Core\Console\Commands\SecurityScanCommand;
use Capell\Core\Console\Commands\SettingsGetCommand;
use Capell\Core\Console\Commands\SettingsSetCommand;
use Capell\Core\Console\Commands\ThemeDoctorCommand;
use Capell\Core\Console\Commands\UninstallExtensionCommand;
use Capell\Core\Console\Commands\UpgradeCommand;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Contracts\AdminPanelUrlResolver;
use Capell\Core\Contracts\BladeComponentResolverInterface;
use Capell\Core\Contracts\Capabilities\FormCatalogue;
use Capell\Core\Contracts\Capabilities\LayoutWidgetHost;
use Capell\Core\Contracts\Database\DatabasePlatform;
use Capell\Core\Contracts\Extensions\BootsExtensionContributionReceiptContext;
use Capell\Core\Contracts\Extensions\RecordsExtensionContributionReceipt;
use Capell\Core\Contracts\Health\HostBusyGate;
use Capell\Core\Contracts\Health\HostMetricsSource;
use Capell\Core\Contracts\Health\ServerSettingsReader;
use Capell\Core\Contracts\InstallStepRunner;
use Capell\Core\Contracts\Makers\MakerRegistryInterface;
use Capell\Core\Contracts\Marketplace\ExtensionEntitlements;
use Capell\Core\Contracts\Media\MediaUploadConfigurationFactory;
use Capell\Core\Contracts\Media\MediaUploadMetadataResolver;
use Capell\Core\Contracts\Metrics\MetricScopeAuthorizer;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Contracts\Privacy\ConsentDecisionLookup;
use Capell\Core\Contracts\Privacy\ConsentDecisionProvider;
use Capell\Core\Contracts\Privacy\PrivacyReviewLedger;
use Capell\Core\Contracts\Privacy\PrivacyReviewResolutions;
use Capell\Core\Contracts\ProjectBuild\ProjectBuildArtifactHandler;
use Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition;
use Capell\Core\Contracts\RedirectResolver;
use Capell\Core\Contracts\Security\ResolvesHostAddresses;
use Capell\Core\Contracts\Security\SanitizesPublicHtml;
use Capell\Core\Contracts\Security\SecurityWeaknessAnalyser;
use Capell\Core\Contracts\Security\SecurityWeaknessCheck;
use Capell\Core\Contracts\Security\SecurityWeaknessRemediation;
use Capell\Core\Data\AssetData;
use Capell\Core\Data\PageVariationData;
use Capell\Core\Data\RenderableDefinitionData;
use Capell\Core\Data\Runtime\RuntimeRoleSelectionData;
use Capell\Core\Enums\AssetComponentEnum;
use Capell\Core\Enums\AssetEnum;
use Capell\Core\Enums\ComponentTypeEnum;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\LivewirePageComponentEnum;
use Capell\Core\Enums\RenderableTypeEnum;
use Capell\Core\Events\DatabaseSchemaChanged;
use Capell\Core\Events\PageSaved;
use Capell\Core\Events\PageUrlsRewritten;
use Capell\Core\Events\PublicationTransitioned;
use Capell\Core\Events\PublicReadEligibilityChanged;
use Capell\Core\Events\ServingCapell;
use Capell\Core\EventSourcing\Contracts\PageStateContributor;
use Capell\Core\EventSourcing\Contributors\AiProvenancePageStateContributor;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Http\Middleware\CapPublicReadResponseCaching;
use Capell\Core\Http\Middleware\DeprecatedHttpSurface;
use Capell\Core\Http\Middleware\EnsureMultiNodeUploadsUseSharedStorage;
use Capell\Core\Listeners\ApproveReviewOnPublication;
use Capell\Core\Listeners\AskAgainForChangedAddress;
use Capell\Core\Listeners\CreateRedirectsForChangedPageUrls;
use Capell\Core\Listeners\DeletePublicFilesAfterPackageRemoval;
use Capell\Core\Listeners\FailHealthRouteWhenPackageCacheIsStale;
use Capell\Core\Listeners\PageTranslationCreatingListener;
use Capell\Core\Listeners\PageTranslationDeletedListener;
use Capell\Core\Listeners\PageTranslationSavedListener;
use Capell\Core\Listeners\PageTranslationSavingListener;
use Capell\Core\Listeners\RebuildContentGraphOnPageRollbackSubscriber;
use Capell\Core\Listeners\RebuildPackageCacheAfterPackageDiscovery;
use Capell\Core\Listeners\RecordFirstSignIn;
use Capell\Core\Listeners\RecordInstallationAfterPackageDiscovery;
use Capell\Core\Listeners\RecordLastSignIn;
use Capell\Core\Listeners\RecordSitePublishedOnHomePagePublication;
use Capell\Core\Listeners\RecordSitePublishedOnHomePageSave;
use Capell\Core\Listeners\RefuseRoleMigrationsOnPublicServer;
use Capell\Core\Listeners\ReindexPropertyReferencesOnCascadeListener;
use Capell\Core\Listeners\SyncPromotedPropertyFieldsOnPageSaved;
use Capell\Core\Listeners\WithdrawPublicReadProjectionsOnEligibilityChanged;
use Capell\Core\Macros\BlueprintMacros;
use Capell\Core\Macros\RouteMacros;
use Capell\Core\Models\ActivityBucket;
use Capell\Core\Models\ActivitySourceDay;
use Capell\Core\Models\ActivitySubjectDay;
use Capell\Core\Models\ActivityVisitor;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\IdempotencyKey;
use Capell\Core\Models\InboundWebhookEvent;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\MetricCollectionRun;
use Capell\Core\Models\MetricDailyRollup;
use Capell\Core\Models\MetricEvent;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
use Capell\Core\Models\PageRoleRestriction;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\RedirectHitDay;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\SlowPageDay;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Models\UpgradeLogEntry;
use Capell\Core\Octane\FlushResettableState;
use Capell\Core\Octane\Resettable;
use Capell\Core\Settings\CoreSettings;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use Capell\Core\Support\Activity\DefaultActivitySettingsReader;
use Capell\Core\Support\Assets\FinishedStylesheetRegistry;
use Capell\Core\Support\Assets\VendorAssetConditionRegistry;
use Capell\Core\Support\Backup\DatabaseBackupDriverRegistry;
use Capell\Core\Support\Backup\Drivers\MySqlDatabaseBackupDriver;
use Capell\Core\Support\Backup\Drivers\PostgresDatabaseBackupDriver;
use Capell\Core\Support\Backup\Drivers\SqliteDatabaseBackupDriver;
use Capell\Core\Support\Blueprints\CoreBlueprintSubjects;
use Capell\Core\Support\BlueprintSubjectRegistry;
use Capell\Core\Support\Bootstrap\EventSourcingBootstrapper;
use Capell\Core\Support\Bootstrap\PackageRegistryBootstrapper;
use Capell\Core\Support\Bootstrap\SettingsBootstrapper;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\CacheDependencyRegistry;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Cache\PublicReadRequestMemo;
use Capell\Core\Support\Cache\ResilientDataStructureCache;
use Capell\Core\Support\Cache\UnfinishedClearings;
use Capell\Core\Support\Capabilities\CapabilityRegistry;
use Capell\Core\Support\CapellCoreManager;
use Capell\Core\Support\Components\ComponentRegistry;
use Capell\Core\Support\Config\LegacyConfigFallback;
use Capell\Core\Support\Console\StoredCommandList;
use Capell\Core\Support\ContentGraph\ContentGraphRegistry;
use Capell\Core\Support\ContentGraph\Extractors\LayoutContentGraphExtractor;
use Capell\Core\Support\ContentGraph\Extractors\MediaContentGraphExtractor;
use Capell\Core\Support\ContentGraph\Extractors\PageContentGraphExtractor;
use Capell\Core\Support\ContentGraph\Extractors\PageEmbedContentGraphExtractor;
use Capell\Core\Support\ContentGraph\Extractors\PagePropertyValueContentGraphExtractor;
use Capell\Core\Support\ContentGraph\Extractors\PageUrlContentGraphExtractor;
use Capell\Core\Support\ContentGraph\Extractors\SiteContentGraphExtractor;
use Capell\Core\Support\ContentGraph\Extractors\TermPropertyValueContentGraphExtractor;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Database\Platforms\MariaDbDatabasePlatform;
use Capell\Core\Support\Database\Platforms\MySqlDatabasePlatform;
use Capell\Core\Support\Database\Platforms\PostgresDatabasePlatform;
use Capell\Core\Support\Database\Platforms\SqliteDatabasePlatform;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Database\UndoneTransactions;
use Capell\Core\Support\Diagnostics\QueueHeartbeat;
use Capell\Core\Support\Diagnostics\SchedulerHeartbeat;
use Capell\Core\Support\Extensions\Deprecations;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\Extensions\ExtensionLifecycleRepository;
use Capell\Core\Support\Extensions\ExtensionOrderingAudit;
use Capell\Core\Support\FirstRun\GuidedSetupStateMemo;
use Capell\Core\Support\Health\ActivityMaintenanceLockHealthCheck;
use Capell\Core\Support\Health\DiskCapacityHealthCheck;
use Capell\Core\Support\Health\ExtensionFilesHealthCheck;
use Capell\Core\Support\Health\ExtensionSetupHealthCheck;
use Capell\Core\Support\Health\HealthCheckRegistry;
use Capell\Core\Support\Health\PackageCacheHealthCheck;
use Capell\Core\Support\HostMonitor\DeferrableTaskPolicy;
use Capell\Core\Support\HostMonitor\HostLoadGate;
use Capell\Core\Support\HostMonitor\LocalHostMetricsSource;
use Capell\Core\Support\HostMonitor\LocalServerSettingsReader;
use Capell\Core\Support\HostMonitor\SchedulerRunRecorder;
use Capell\Core\Support\Http\ProcessHostAddressResolver;
use Capell\Core\Support\Install\ApplicationInstallation;
use Capell\Core\Support\Install\FreshProcessInstallStepRunner;
use Capell\Core\Support\Install\InProcessInstallStepRunner;
use Capell\Core\Support\Install\InstallPatchRegistry;
use Capell\Core\Support\Install\InstallRunState;
use Capell\Core\Support\Install\Patches\CoreInstallPatches;
use Capell\Core\Support\Install\UnavailableAdminPanelUrlResolver;
use Capell\Core\Support\Links\LinkableContentRegistry;
use Capell\Core\Support\Links\PageLinkableContentProvider;
use Capell\Core\Support\Locale\LanguageFallback;
use Capell\Core\Support\Makers\BuiltIn\ActionMaker;
use Capell\Core\Support\Makers\BuiltIn\AssetBladeComponentMaker;
use Capell\Core\Support\Makers\BuiltIn\BlueprintMaker;
use Capell\Core\Support\Makers\BuiltIn\CoreSchemaMaker;
use Capell\Core\Support\Makers\BuiltIn\DataMaker;
use Capell\Core\Support\Makers\BuiltIn\ExtenderMaker;
use Capell\Core\Support\Makers\BuiltIn\LayoutMaker;
use Capell\Core\Support\Makers\BuiltIn\PageBladeComponentMaker;
use Capell\Core\Support\Makers\BuiltIn\PageLivewireComponentMaker;
use Capell\Core\Support\Makers\BuiltIn\PageTypeMaker;
use Capell\Core\Support\Makers\MakerRegistry;
use Capell\Core\Support\Makers\MakerSafety;
use Capell\Core\Support\Marketplace\CommercialCatalogueStore;
use Capell\Core\Support\Marketplace\ExtensionCommercialPolicy;
use Capell\Core\Support\Marketplace\InstallReceipts;
use Capell\Core\Support\Marketplace\NullExtensionEntitlements;
use Capell\Core\Support\Marketplace\SignedPackageLicenceManifest;
use Capell\Core\Support\Media\BackendResolver;
use Capell\Core\Support\Media\GuardedFileAdder;
use Capell\Core\Support\Media\ImageUrlPolicy;
use Capell\Core\Support\Media\MediaCompositionGuidanceRegistry;
use Capell\Core\Support\Media\SpatieMediaUploadConfigurationFactory;
use Capell\Core\Support\Media\SpatieMediaUploadMetadataResolver;
use Capell\Core\Support\Metrics\DenyMetricScopeAuthorizer;
use Capell\Core\Support\Metrics\MetricCollectorRegistry;
use Capell\Core\Support\Metrics\MetricEventRegistry;
use Capell\Core\Support\Metrics\MetricsManager;
use Capell\Core\Support\Migration\MigrationFilesystem;
use Capell\Core\Support\Migration\MigrationFilesystemInterface;
use Capell\Core\Support\Migration\MigrationRootRegistry;
use Capell\Core\Support\Models\ModelInterceptorRegistry;
use Capell\Core\Support\OutboundEventRegistry;
use Capell\Core\Support\PackageRegistry\CapellPackageRegistry;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Capell\Core\Support\PackageRegistry\UnloadablePackages;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\ExtensionQuarantineGate;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Permissions\AccessReadMemo;
use Capell\Core\Support\Permissions\EmbeddedAbilityGate;
use Capell\Core\Support\Permissions\EmbeddedUserAccess;
use Capell\Core\Support\Permissions\EmbeddedUserQuestions;
use Capell\Core\Support\Permissions\GlobalAdminRequestState;
use Capell\Core\Support\Permissions\LaravelPolicyNames;
use Capell\Core\Support\Permissions\NoRoleTemplatePermissions;
use Capell\Core\Support\Permissions\TraitUserAccess;
use Capell\Core\Support\Plugins\PluginPackagesFetcher;
use Capell\Core\Support\Presentation\PresentationPresetRegistry;
use Capell\Core\Support\Privacy\ConsentSettings;
use Capell\Core\Support\Privacy\DefaultConsentDecisionLookup;
use Capell\Core\Support\Privacy\DefaultConsentDecisionProvider;
use Capell\Core\Support\Privacy\EmptyPrivacyReviewLedger;
use Capell\Core\Support\Privacy\PrivacySubjectRegistry;
use Capell\Core\Support\Privacy\UnresolvedPrivacyReviewResolutions;
use Capell\Core\Support\Process\ProcessFactoryInterface;
use Capell\Core\Support\Process\SymfonyProcessFactory;
use Capell\Core\Support\ProjectBuild\ProjectBuildArtifactHandlerRegistry;
use Capell\Core\Support\ProjectBuild\ProjectBuildManifestMigrationRegistry;
use Capell\Core\Support\ProjectBuild\SiteSpecProjectBuildArtifactHandler;
use Capell\Core\Support\Properties\PropertyBreachReports;
use Capell\Core\Support\PublicRead\PublicListingRegistry;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Core\Support\PublicRead\PublicPageTextFailures;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Core\Support\PublicRead\PublicReadEligibilityRevision;
use Capell\Core\Support\PublicRead\PublicReadEligibilityState;
use Capell\Core\Support\PublicRead\PublicReadResponseStamps;
use Capell\Core\Support\PublicRead\PublicReadWithdrawalSteps;
use Capell\Core\Support\Publishing\GatePublicationTransitionAuthorizer;
use Capell\Core\Support\Publishing\PublicationReadinessRegistry;
use Capell\Core\Support\Publishing\ScheduledPublicationRegistry;
use Capell\Core\Support\Redirects\PageUrlRedirectHitRecorder;
use Capell\Core\Support\Redirects\PageUrlRedirectResolver;
use Capell\Core\Support\Renderables\RenderableRegistry;
use Capell\Core\Support\Runtime\RuntimeRoleBootstrap;
use Capell\Core\Support\Runtime\RuntimeRoleCachePaths;
use Capell\Core\Support\Runtime\RuntimeRoleProviderPolicy;
use Capell\Core\Support\Runtime\RuntimeRoleResolver;
use Capell\Core\Support\Scheduling\RunScheduledCommandInProcess;
use Capell\Core\Support\Security\Checks\AutoUpdatesOffForAdvisoryCheck;
use Capell\Core\Support\Security\Checks\DebugEnabledCheck;
use Capell\Core\Support\Security\Checks\InsecureCookieCheck;
use Capell\Core\Support\Security\Checks\KeyMissingCheck;
use Capell\Core\Support\Security\Checks\SecurityAdvisoryCheck;
use Capell\Core\Support\Security\Checks\UrlNotHttpsCheck;
use Capell\Core\Support\Security\HtmlSanitizerProfileRegistry;
use Capell\Core\Support\Security\LockdownStaticCacheSwitcher;
use Capell\Core\Support\Security\LockdownStore;
use Capell\Core\Support\Security\NullSecurityWeaknessAnalyser;
use Capell\Core\Support\Security\PublicHtmlSanitizer;
use Capell\Core\Support\Security\Remediations\AutoUpdatesForAdvisoryRemediation;
use Capell\Core\Support\Security\Remediations\DebugEnabledRemediation;
use Capell\Core\Support\Security\Remediations\InsecureCookieRemediation;
use Capell\Core\Support\Security\SecurityWeaknessRegistry;
use Capell\Core\Support\Security\SiteOwnedHosts;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Core\Support\SiteAccess\SiteAccessPolicyRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecExporterRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecPresetRegistry;
use Capell\Core\Support\SlowPages\RequestMeter;
use Capell\Core\Support\Subscriber\SubscriberManager;
use Capell\Core\Support\Subscriber\SubscriberRegistry;
use Capell\Core\Support\TableName;
use Capell\Core\Support\Themes\LayoutViewRegistry;
use Capell\Core\Support\Themes\ThemeChromeRegistry;
use Capell\Core\Support\Themes\ThemeInstallDefaultsRegistry;
use Capell\Core\Support\Upgrade\IndexPropertyValueReferencesUpgradeStep;
use Capell\Core\Support\Upgrade\LiftGuidedSetupHiddenMarksUpgradeStep;
use Capell\Core\Support\Upgrade\PutExtensionFilesInPlaceUpgradeTask;
use Capell\Core\Support\Upgrade\RecordPublishedSitesUpgradeStep;
use Capell\Core\Support\Upgrade\RenameStoredPeopleUpgradeTask;
use Capell\Core\Support\Upgrade\RepairPageTreeUpgradeStep;
use Capell\Core\Support\Url\PageUrlRewriteContext;
use Capell\Core\ThemeStudio\Assets\ThemeTokenStore;
use Capell\Core\ThemeStudio\Contracts\ThemeRuntimeSettings;
use Capell\Core\ThemeStudio\Discovery\LocalAppThemeDefinitionRepository;
use Capell\Core\ThemeStudio\Http\Middleware\ResolveThemePreviewContext;
use Capell\Core\ThemeStudio\Preview\ThemePreviewContext;
use Capell\Core\ThemeStudio\Preview\ThemePreviewSigner;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Capell\Core\ThemeStudio\Theme\PagePresentationRegistry;
use Capell\Core\ThemeStudio\Theme\ThemeRegistry;
use Capell\Core\ThemeStudio\Theme\WidgetPresentationRegistry;
use Composer\InstalledVersions;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Schema\Blueprint as SchemaBlueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\WorkerStarting;
use Override;
use Spatie\LaravelData\Support\Caching\DataStructureCache;
use Spatie\LaravelPackageTools\Package;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\Models\Observers\MediaObserver;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;
use Spatie\Permission\Models\Role;
use Throwable;

class CapellServiceProvider extends AbstractPackageServiceProvider
{
    public static string $name = 'capell';

    public static string $packageName = 'capell-app/capell';

    private bool $themePreviewMiddlewareRegistered = false;

    #[Override]
    public function registeringPackage(): void
    {
        $resolvedManager = CapellCore::getFacadeRoot();
        $coreManager = $resolvedManager instanceof CapellCoreManager ? $resolvedManager : new CapellCoreManager;

        $this->app->singleton(
            CapellCoreManager::class,
            static fn (): CapellCoreManager => $coreManager,
        );
        $this->app->singletonIf(ApplicationInstallation::class);
        $this->app->singleton(TableName::class);
        $this->app->singleton(MigrationRootRegistry::class);
        $this->app->singleton(ComponentRegistry::class);
        $this->app->singleton(FinishedStylesheetRegistry::class);
        $this->app->singleton(ExtensionQuarantineGate::class);
        $this->app->tag([ExtensionQuarantineGate::class], Resettable::TAG);
        $this->app->alias(CapellCoreManager::class, 'capell-admin');
        $this->registerRuntimeRole();
        $this->registerSettingsSchemaRegistry();
        $this->bindManagers();
        $this->app->scoped(RuntimeSchemaState::class);
        $this->app->scoped(PublicReadRequestMemo::class);
        // Receipts handed to an install command, held for that command's process only.
        $this->app->scoped(InstallReceipts::class);
        // Resolved each time, so the paths follow the application's current base and bootstrap paths.
        $this->app->bind(PackageCacheFreshness::class, static fn (Application $app): PackageCacheFreshness => new PackageCacheFreshness(
            $app->make(Filesystem::class),
            $app->basePath(),
            $app->bootstrapPath('cache'),
            UnloadablePackages::of($app),
        ));
        Event::listen(DiagnosingHealth::class, FailHealthRouteWhenPackageCacheIsStale::class);
        Event::listen(QueryExecuted::class, GlobalAdminRequestState::recordWrite(...));
        $this->app->singleton(AccessReadMemo::class);
        $this->app->tag([AccessReadMemo::class], Resettable::TAG);
        AccessReadMemo::watch($this->app->make(Dispatcher::class));
        UndoneTransactions::watch($this->app->make(Dispatcher::class), $this->app->resolved('db') ? DB::getConnections() : []);
        // A write anywhere may change a memoised page lookup; forget them all.
        Event::listen(['eloquent.saved: *', 'eloquent.deleted: *', 'eloquent.restored: *'], static function (): void {
            if (app()->resolved(PublicReadRequestMemo::class)) {
                resolve(PublicReadRequestMemo::class)->flush();
            }
        });
        // A schema read before migrations ran in this process describes the old
        // schema; forget it, as the installer forgets its own table state.
        Event::listen([DatabaseSchemaChanged::class, MigrationsEnded::class], static function (): void {
            if (app()->resolved(RuntimeSchemaState::class)) {
                resolve(RuntimeSchemaState::class)->flush();
            }

            // The cache manager probes a cache table on its own connection itself.
            if (app()->resolved(CapellCacheManager::class)) {
                resolve(CapellCacheManager::class)->flushLocalCache();
            }
        });
        $this->app->scoped(StoreNotificationDataAsJsonAction::class);
        $ownConnection = config('database.default');
        Event::listen(MigrationsEnded::class, static function (MigrationsEnded $event) use ($ownConnection): void {
            // `migrate --database=other` makes the other connection the default while it runs.
            // With a direct connection beside a pooled one, Laravel migrates on `<name>::direct`.
            $migrating = resolve('migrator')->getConnection();
            $isOwnConnection = $migrating === null || Str::before($migrating, '::') === $ownConnection;

            if ($event->method === 'up' && $isOwnConnection && ! ($event->options['pretend'] ?? false)) {
                StoreNotificationDataAsJsonAction::run();
            }
        });
        $this->app->scoped(ProjectBuildArtifactHandlerRegistry::class);
        $this->app->scoped(ProjectBuildManifestMigrationRegistry::class);
        $this->app->tag([SiteSpecProjectBuildArtifactHandler::class], ProjectBuildArtifactHandler::TAG);
        $this->app->scoped(SiteSpecApplierRegistry::class);
        $this->app->scoped(SiteSpecExporterRegistry::class);
        $this->app->scoped(GuidedSetupStateMemo::class);
        $this->app->scoped(SiteSpecPresetRegistry::class);
        $this->app->scoped(PageUrlRewriteContext::class);
        $this->app->scoped(PropertyBreachReports::class);
        $this->app->scoped(ResolvePublicPageableMorphTypesAction::class);
        $this->app->scoped(HydratePageLanguagesAction::class);

        // `backup` and `redirects` were Capell's config keys before they were prefixed.
        LegacyConfigFallback::carryRenamedKeys($this->app->make(Repository::class));

        $installation = $this->app->make(ApplicationInstallation::class);
        $installedAtStart = $installation->isInstalled();
        // Capell's media model reads a column the install adds, so until then the application keeps its own.
        $installation->whenInstalled(function () use ($installedAtStart): void {
            config(['media-library.media_model' => Media::class]);
            // Every media-library write resolves its adder here, so imports, packages and
            // forged requests meet the same upload content policy as the admin forms.
            $this->app->bind(FileAdder::class, GuardedFileAdder::class);

            // The media library has started by then, and watches the application's own model only.
            if (! $installedAtStart) {
                Media::observe($this->app->make(config('media-library.media_observer', MediaObserver::class)));
            }
        });

        if (config('capell.database.external_tables.tags', 'tags') !== 'tags'
            && InstalledVersions::isInstalled('spatie/laravel-tags')
            && config('tags.tag_model', TableName::SPATIE_TAG_MODEL) === TableName::SPATIE_TAG_MODEL) {
            require_once dirname(__DIR__, 2) . '/stubs/external-tag-model.php.stub';
            config(['tags.tag_model' => 'Capell\\Core\\Models\\ExternalTag']);
        }

        $this->app->register(MediaLibraryServiceProvider::class);
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', self::$name);
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-core');
        // Laravel brings its own messages in English only. The app's folder is named again so its own wording still wins.
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/framework-lang');
        $this->loadTranslationsFrom($this->app->langPath());

        parent::registeringPackage();
    }

    public function bootingPackage(): void
    {
        InstallRunState::listenForOwnWrites();
        $this
            ->registerPublishCommands()
            ->registerAboutInfo('capell-app/core')
            ->keepInstallationRecordTrue();

        // Until Capell is installed, the application keeps its own routes, type names and policies.
        $this->app->make(ApplicationInstallation::class)->whenInstalled(function (): void {
            $this->loadRoutesFrom(__DIR__ . '/../../routes/reporting.php');
            $this
                ->registerMorphMap()
                ->registerPageVariationMorphAliases()
                ->registerGatePolicyGuesser();
        });

        $this
            ->registerEmbeddedAbilityGate()
            ->registerTranslationEvents()
            ->bootEventSourcing();
    }

    public function configurePackage(Package $package): void
    {
        $package->name(self::$name)
            ->hasConfigFile(['capell-backup', 'capell', 'capell-reporting', 'capell-redirects'])
            ->hasTranslations();

        if (! $this->app->runningInConsole()) {
            return;
        }

        Event::listen(CommandFinished::class, RecordInstallationAfterPackageDiscovery::class);
        Event::listen(CommandFinished::class, RebuildPackageCacheAfterPackageDiscovery::class);
        Event::listen(CommandFinished::class, DeletePublicFilesAfterPackageRemoval::class);

        $package->hasCommands([
            AgentDoctorCommand::class,
            AgentSchemaVerifyCommand::class,
            AuditSiteDomainOriginsCommand::class,
            CacheComponentsCommand::class,
            BackupHealthCommand::class,
            ReconcilePublicReadProjectionsCommand::class,
            ReplayInboundWebhookEventCommand::class,
            CloudBootstrapCommand::class,
            ClearComponentsCacheCommand::class,
            CoreFakerCommand::class,
            CreateBackupCommand::class,
            DeleteMigrationsCommand::class,
            AdoptTableCommand::class,
            DoctorCommand::class,
            SecurityScanCommand::class,
            SecurityRefreshNodeCommand::class,
            HashExtensionContentsCommand::class,
            ReleaseExtensionQuarantineCommand::class,
            ExtensionAuditCommand::class,
            ExtensionPlaygroundCommand::class,
            FakerCommand::class,
            HealthProbeCommand::class,
            HealthCheckCommand::class,
            HealthCommand::class,
            InitializeScreenshotRecordStateFixtureCommand::class,
            ExportSiteSpecCommand::class,
            ImportSiteSpecCommand::class,
            InstallExtensionCommand::class,
            PublishExtensionFilesCommand::class,
            ImportMarketplaceReceiptsCommand::class,
            UninstallExtensionCommand::class,
            InstallCommand::class,
            InstallStepCommand::class,
            MakeCommand::class,
            MakeActionCommand::class,
            MakeDataCommand::class,
            MakeExtenderCommand::class,
            MakeExtensionCommand::class,
            MakeSchemaCommand::class,
            MakeThemeCommand::class,
            PackageLintCommand::class,
            MakeBlueprintCommand::class,
            MakePageTypeCommand::class,
            MakeLayoutCommand::class,
            ActivateThemeCommand::class,
            SettingsGetCommand::class,
            SettingsSetCommand::class,
            UpgradeCommand::class,
            RollbackCommand::class,
            RollupMetricEventsCommand::class,
            RollupActivityMetricsCommand::class,
            PruneActivityBucketsCommand::class,
            PruneActivityVisitorsCommand::class,
            PruneEditorScratchDraftsCommand::class,
            ReconcileSitePublicationMilestonesCommand::class,
            PruneMetricDailyRollupsCommand::class,
            RestoreBackupCommand::class,
            RuntimeRefreshCommand::class,
            ThemeDoctorCommand::class,
            AuditStoredMediaUploadsCommand::class,
            RepairLinkedVideoMediaCommand::class,
            RepairPageTreeCommand::class,
            PurgeSoftDeletedMediaCommand::class,
            PublishComponentsCommand::class,
            PublishMigrationsCommand::class,
            PruneBackupsCommand::class,
            PackageCacheCommand::class,
            PackageClearCacheCommand::class,
        ]);
    }

    #[Override]
    public function packageRegistered(): void
    {
        LanguageFallback::register($this->app);

        // Protected providers need the merged Marketplace instance configuration at first registration.
        $this->app->make(PackageRegistryBootstrapper::class)->bootstrap();
        $this->app->booted(static fn (Application $app) => $app->make(PackageCacheFreshness::class)->reportLeftOut());

        $this
            ->registerPublicationTransitions()
            ->registerMailMarkdownComponents()
            ->registerLocalAppThemeDiscovery()
            ->registerMacros()
            ->registerOctaneStateReset()
            ->registerModels()
            ->registerProtectedTables()
            ->registerActivitySettings()
            ->registerMetricSchedule()
            ->registerEditorScratchDraftSchedule()
            ->registerSitePublicationMilestoneSchedule()
            ->registerInboundWebhookPruneSchedule()
            ->registerPublicReadWithdrawalRetrySchedule()
            ->registerBackupPruneSchedule()
            ->registerSecurityScanSchedule()
            ->registerSchedulerHeartbeat()
            ->registerHostMonitor()
            ->registerSlowPages()
            ->registerLinkableContentProviders()
            ->registerConfigSettings()
            ->registerComponentTypes()
            ->registerCoreRenderables()
            ->registerTypes()
            ->registerAssets()
            ->registerDiscoverableComponents()
            ->registerMakers()
            ->registerContentGraphExtractors()
            ->registerThemeRuntime()
            ->registerMultiNodeUploadGuard()
            ->registerDeprecatedHttpSurfaceMiddleware()
            ->registerPublicReadResponseCaching()
            ->registerOptimization()
            ->registerLockdownStore()
            ->registerRedirectBehavior()
            ->registerEventSourcing()
            ->configureMailMarkdownLogo()
            ->dispatchServingEvent();
    }

    /** @return class-string */
    #[Override]
    protected function packageSettingClass(): string
    {
        return CoreSettings::class;
    }

    private function registerPublicationTransitions(): self
    {
        $this->app->bind(
            AuthorizesPublicationTransition::class,
            GatePublicationTransitionAuthorizer::class,
        );

        Event::listen(PublicationTransitioned::class, RecordSitePublishedOnHomePagePublication::class);
        Event::listen(PublicationTransitioned::class, ApproveReviewOnPublication::class);
        Event::listen(PageSaved::class, RecordSitePublishedOnHomePageSave::class);
        Event::listen(Login::class, RecordFirstSignIn::class);
        Event::listen(Login::class, RecordLastSignIn::class);
        // An application may name its people's model in a provider of its own, so ask once every provider has started.
        $this->app->booted(fn () => $this->registerChangedAddresses());
        // Sites that were live before go-live dates were recorded.
        $this->app->tag([RecordPublishedSitesUpgradeStep::class, LiftGuidedSetupHiddenMarksUpgradeStep::class], 'capell.upgrade-steps');
        $this->app->tag([RenameStoredPeopleUpgradeTask::class], 'capell.upgrade-tasks');
        // Page trees damaged before changes to them took turns.
        $this->app->tag([RepairPageTreeUpgradeStep::class], 'capell.upgrade-steps');
        $this->app->tag([PutExtensionFilesInPlaceUpgradeTask::class], 'capell.upgrade-tasks');
        $this->app->tag([AiProvenancePageStateContributor::class], PageStateContributor::TAG);

        return $this;
    }

    /** Every kind of person who can sign in. */
    private function registerChangedAddresses(): void
    {
        $models = collect((array) config('auth.providers'))->pluck('model')
            ->filter(static fn (mixed $model): bool => is_string($model) && $model !== '')
            ->unique();

        foreach ($models as $model) {
            Event::listen('eloquent.updating: ' . $model, [AskAgainForChangedAddress::class, 'handle']);
        }
    }

    private function registerRuntimeRole(): void
    {
        if (! $this->app->bound(RuntimeRoleSelectionData::class)) {
            $resolver = RuntimeRoleResolver::fromEnvironment();
            $this->app->instance(RuntimeRoleSelectionData::class, $resolver->selection());
            $this->app->instance(RuntimeRoleResolver::class, $resolver);
        }

        if (! $this->app->bound(RuntimeRoleResolver::class)) {
            $this->app->singleton(
                RuntimeRoleResolver::class,
                fn (): RuntimeRoleResolver => new RuntimeRoleResolver(
                    $this->app->make(RuntimeRoleSelectionData::class),
                ),
            );
        }

        RuntimeRoleBootstrap::assertConfigured(
            $this->app,
            $this->app->make(RuntimeRoleSelectionData::class),
        );

        $this->app->singletonIf(RuntimeRoleProviderPolicy::class);
        $this->app->singletonIf(
            RuntimeRoleCachePaths::class,
            fn (): RuntimeRoleCachePaths => new RuntimeRoleCachePaths($this->app),
        );

        Event::listen(MigrationStarted::class, RefuseRoleMigrationsOnPublicServer::class);
    }

    /**
     * Boot-phase event-sourcing wiring: the recording bridge that records a
     * revision after every page save. Projector/reactor registration happens in
     * the register phase (see registerEventSourcing) so it is in place before
     * Spatie builds the Projectionist during its own boot.
     */
    private function bootEventSourcing(): self
    {
        $this->app->make(EventSourcingBootstrapper::class)->boot();

        return $this;
    }

    /**
     * Register the reusable event-sourcing foundation. The engine itself
     * (stored events, projectors, reactors) is owned by core; admin and other
     * packages opt their models in via the EventSourcedRegistry. See the
     * sanctioned Package Independence exception documented in CONTRIBUTING.md.
     */
    private function registerEventSourcing(): self
    {
        $this->app->make(EventSourcingBootstrapper::class)->register();

        return $this;
    }

    private function registerMailMarkdownComponents(): self
    {
        ConfigureMailMarkdownComponentsAction::run();

        return $this;
    }

    private function registerOctaneStateReset(): self
    {
        $this->app->singleton(FlushResettableState::class);
        $this->app->tag([SiteOwnedHosts::class], Resettable::TAG);

        // A queued job is an operation too. Workers never see Octane's reset, so without
        // this, state read from the shared store for one job would answer for every later
        // job in the process. A sync job runs inside the operation that dispatched it, so
        // flushing there would undo that operation's own state mid-flight.
        $this->app->make(Dispatcher::class)->listen(
            JobProcessing::class,
            function (JobProcessing $event): void {
                if ($event->job instanceof SyncJob) {
                    return;
                }

                $this->app->make(FlushResettableState::class)->handle($this->app);
            },
        );

        if (! interface_exists(OperationTerminated::class)) {
            return $this;
        }

        $this->app->make(Dispatcher::class)->listen(
            OperationTerminated::class,
            function (object $event): void {
                $sandbox = method_exists($event, 'sandbox') ? $event->sandbox() : null;
                $application = $sandbox instanceof Application ? $sandbox : $this->app;

                $application->make(FlushResettableState::class)->handle($application);
            },
        );

        // State read while the worker booted would otherwise answer the first request,
        // however long the worker then sat idle.
        $this->app->make(Dispatcher::class)->listen(
            WorkerStarting::class,
            static function (WorkerStarting $event): void {
                $event->app->make(FlushResettableState::class)->handle($event->app);
            },
        );

        return $this;
    }

    private function registerLocalAppThemeDiscovery(): self
    {
        $this->app->singleton(LocalAppThemeDefinitionRepository::class);

        return $this;
    }

    private function keepInstallationRecordTrue(): self
    {
        Event::listen(MigrationsEnded::class, static function (): void {
            resolve(ApplicationInstallation::class)->checkDatabase();
        });

        // The install begins the installation itself, once it knows which panel it goes into.
        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            if (str_starts_with($event->command, 'capell:') && $event->command !== 'capell:install') {
                resolve(ApplicationInstallation::class)->runWaiting();
            }
        });

        if (! $this->app->runningInConsole()) {
            $this->app->terminating(static function (): void {
                resolve(ApplicationInstallation::class)->checkAgain();
            });
        }

        return $this;
    }

    private function registerMorphMap(): self
    {
        // Role activity already stores FQCNs; subject queries must use that same type.
        // A picture of a draft is a file of the draft.
        $morphMap = [Role::class => Role::class, 'page_draft' => PageDraft::class];

        foreach (CapellCore::getModels() as $name => $modelClass) {
            $morphMap[Str::snake($name)] = $modelClass;
        }

        if (InstallMode::isEmbedded()) {
            // The application's own models keep the names its tables already store them under.
            RegisterModelMorphMapAction::run($morphMap);

            return $this;
        }

        $userModel = config('auth.providers.users.model');

        if (is_string($userModel) && is_subclass_of($userModel, Model::class)) {
            if (! array_key_exists('User', Relation::morphMap())) {
                $morphMap['User'] = $userModel;
            }

            $morphMap[$userModel] = $userModel;
        }

        RegisterModelMorphMapAction::run($morphMap);
        Relation::requireMorphMap();

        return $this;
    }

    private function registerGatePolicyGuesser(): self
    {
        $capellGuess = static fn (string $modelClass): string => 'App\\Policies\\' . class_basename($modelClass) . 'Policy';

        // An application may keep its policies in folders, as Laravel lets it. Laravel's places for a package's
        // model hold the package's own policy: one the owner wrote for that model goes before it. Inside a panel
        // of the application's own, a policy of that name may be for its own model, so it has to name the package's.
        Gate::guessPolicyNamesUsing(static function (string $modelClass) use ($capellGuess): array {
            $owners = $capellGuess($modelClass);
            $ownersFirst = ! str_starts_with($modelClass, 'App\\')
                && (! InstallMode::isEmbedded() || LaravelPolicyNames::policyNamesModel($owners, $modelClass));

            return $ownersFirst
                ? [$owners, ...LaravelPolicyNames::for($modelClass)]
                : [...LaravelPolicyNames::for($modelClass), $owners];
        });

        return $this;
    }

    private function registerEmbeddedAbilityGate(): self
    {
        if (InstallMode::isEmbedded()) {
            EmbeddedAbilityGate::register(Gate::getFacadeRoot());
            EmbeddedUserQuestions::register();
        }

        return $this;
    }

    private function registerMacros(): self
    {
        SchemaBlueprint::mixin(new BlueprintMacros);
        Router::mixin(new RouteMacros);

        return $this;
    }

    private function bindManagers(): self
    {
        $this->app->bind(
            BladeComponentResolverInterface::class,
            BladeComponentFacadeResolver::class,
        );

        $this->app->singleton(BackendResolver::class);
        $this->app->singleton(MediaCompositionGuidanceRegistry::class);
        $this->app->bindIf(AdminPanelUrlResolver::class, UnavailableAdminPanelUrlResolver::class);
        $this->app->bindIf(RoleTemplatePermissions::class, NoRoleTemplatePermissions::class);
        $this->app->bindIf(UserAccess::class, static fn (Application $app): UserAccess => InstallMode::isEmbedded()
            ? $app->make(EmbeddedUserAccess::class)
            : $app->make(TraitUserAccess::class));
        $this->app->bindIf(ExtensionEntitlements::class, NullExtensionEntitlements::class);
        $this->app->singletonIf(CommercialCatalogueStore::class);
        $this->app->singletonIf(SignedPackageLicenceManifest::class);
        $this->app->singletonIf(ExtensionCommercialPolicy::class);
        $this->app->bindIf(ResolvesHostAddresses::class, ProcessHostAddressResolver::class);
        $this->app->bindIf(MediaUploadConfigurationFactory::class, SpatieMediaUploadConfigurationFactory::class);
        $this->app->bindIf(MediaUploadMetadataResolver::class, SpatieMediaUploadMetadataResolver::class);
        // Keep these legacy class names as strings so the compatibility binding
        // remains available without creating a new deprecated symbol reference.
        $this->app->bindIf(
            'Capell\\Core\\Contracts\\Media\\MediaFieldFactory',
            'Capell\\Core\\Support\\Media\\SpatieMediaFieldFactory',
        );

        $this->app->singleton(CapellCacheManager::class);
        $this->app->singleton(UnfinishedClearings::class);
        $this->app->singleton(AfterSave::class);
        $this->app->tag([AfterSave::class, UnfinishedClearings::class], Resettable::TAG);
        // Fired once everything that waited for the commit has run.
        Event::listen(TransactionCommitted::class, function (): void {
            if ($this->app->resolved(UnfinishedClearings::class)) {
                $this->app->make(UnfinishedClearings::class)->removeDone();
            }
        });
        // Data structures are cached in the configured store, which on a fresh install is a database
        // table the migrations have not created yet. Read it as a miss rather than abort the install.
        $this->app->extend(
            DataStructureCache::class,
            static fn (DataStructureCache $cache): DataStructureCache => $cache::class === DataStructureCache::class
                ? new ResilientDataStructureCache((array) config('data.structure_caching.cache'))
                : $cache,
        );
        $this->app->singleton(ModelInterceptorRegistry::class);
        $this->app->singletonIf(CapellPackageRegistry::class);
        $this->app->singletonIf(StoredCommandList::class);
        Event::listen(ArtisanStarting::class, function (): void {
            $this->app->make(StoredCommandList::class)->apply();
        });
        $this->app->singletonIf(InstalledRuntimeLifecycle::class);

        $runtime = $this->app->make(InstalledRuntimeLifecycle::class);
        $this->app->afterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler) use ($runtime): void {
            if ($handler instanceof Handler) {
                $handler->reportable(static fn (Throwable $exception): bool => ! $runtime->wasReported($exception));
            }
        });
        $this->app->singleton(ExtensionContributionReceiptRegistry::class);
        $this->app->singleton(ExtensionOrderingAudit::class);
        $this->app->singleton(Deprecations::class);
        $this->app->alias(ExtensionContributionReceiptRegistry::class, RecordsExtensionContributionReceipt::class);
        $this->app->alias(ExtensionContributionReceiptRegistry::class, BootsExtensionContributionReceiptContext::class);

        $this->app->tag([CapellCoreManager::class, ComponentRegistry::class], Resettable::TAG);
        $this->app->scoped(ImageUrlPolicy::class);
        $this->app->singleton(PackageSurfaceRegistrar::class, fn ($app): PackageSurfaceRegistrar => new PackageSurfaceRegistrar(
            $app->make(CapellCoreManager::class),
            $app->make(SettingsSchemaRegistry::class),
            $app->make(MetricCollectorRegistry::class),
            $app->make(OutboundEventRegistry::class),
            $app->make(BlueprintSubjectRegistry::class),
            $app->make(ExtensionContributionReceiptRegistry::class),
            $app->make(SecurityWeaknessRegistry::class),
            $app,
            $app->make(CapabilityRegistry::class),
        ));
        $this->app->singleton(SecurityWeaknessRegistry::class);
        // Packages extend sanitiser profiles while booting; the contract resolves a fresh sanitiser over them.
        $this->app->singleton(HtmlSanitizerProfileRegistry::class);
        $this->app->bindIf(SanitizesPublicHtml::class, PublicHtmlSanitizer::class);
        // Optional packages provide Core capability contracts while booting; consumers resolve them by interface.
        $this->app->singleton(CapabilityRegistry::class);
        $this->app->bind(FormCatalogue::class, static fn (Application $app): FormCatalogue => $app->make(CapabilityRegistry::class)->get(FormCatalogue::class));
        $this->app->bind(LayoutWidgetHost::class, static fn (Application $app): LayoutWidgetHost => $app->make(CapabilityRegistry::class)->get(LayoutWidgetHost::class));
        $this->app->bindIf(SecurityWeaknessAnalyser::class, NullSecurityWeaknessAnalyser::class);
        $this->app->tag([DebugEnabledCheck::class, UrlNotHttpsCheck::class, KeyMissingCheck::class,
            InsecureCookieCheck::class, SecurityAdvisoryCheck::class,
            AutoUpdatesOffForAdvisoryCheck::class], SecurityWeaknessCheck::TAG);
        $this->app->tag([DebugEnabledRemediation::class, InsecureCookieRemediation::class,
            AutoUpdatesForAdvisoryRemediation::class], SecurityWeaknessRemediation::TAG);
        $this->app->singleton(OutboundEventRegistry::class);
        $this->app->singleton(BlueprintSubjectRegistry::class);
        // Packages register models whose visible_from/visible_until the scheduled-publication sweep watches.
        $this->app->singleton(ScheduledPublicationRegistry::class);
        // Packages declare the cache keys their public output depends on without depending on Frontend.
        $this->app->singleton(CacheDependencyRegistry::class);
        $this->app->booted(function (): void {
            // Tags are collected once per class here and again for every package
            // that boots late, inside PackageSurfaceRegistrar::duringPackageInstallation().
            $security = $this->app->make(SecurityWeaknessRegistry::class);
            $security->adoptTagged($this->app);

            $security->freeze();
            $this->app->make(OutboundEventRegistry::class)->freeze();
            $this->app->make(BlueprintSubjectRegistry::class)->freeze();
            $this->app->make(CapabilityRegistry::class)->freeze();
            $this->app->make(ScheduledPublicationRegistry::class)->freeze();
        });
        $this->app->singleton(SubscriberRegistry::class);
        $this->app->alias(SubscriberRegistry::class, SubscriberManager::class);
        $this->app->singleton(RenderableRegistry::class);
        $this->app->singleton(LinkableContentRegistry::class);
        $this->app->singleton(ContentGraphRegistry::class, fn (): ContentGraphRegistry => new ContentGraphRegistry($this->app));
        $this->app->singleton(ThemeChromeRegistry::class);
        $this->app->singleton(LayoutViewRegistry::class);
        $this->app->singleton(ThemeInstallDefaultsRegistry::class);
        $this->app->singleton(InstallPatchRegistry::class, fn ($app): InstallPatchRegistry => new InstallPatchRegistry(
            $app->bound(RecordsExtensionContributionReceipt::class)
                ? $app->make(RecordsExtensionContributionReceipt::class)
                : null,
        ));
        $this->callAfterResolving(InstallPatchRegistry::class, static function (InstallPatchRegistry $registry): void {
            CoreInstallPatches::register($registry);
        });
        $this->app->singleton(PublicationReadinessRegistry::class, fn ($app): PublicationReadinessRegistry => new PublicationReadinessRegistry($app));
        $this->app->singleton(PrivacySubjectRegistry::class, fn ($app): PrivacySubjectRegistry => new PrivacySubjectRegistry($app));
        $this->app->bindIf(PrivacyReviewResolutions::class, UnresolvedPrivacyReviewResolutions::class);
        $this->app->bindIf(PrivacyReviewLedger::class, EmptyPrivacyReviewLedger::class);
        $this->app->singleton(HealthCheckRegistry::class);
        $this->callAfterResolving(HealthCheckRegistry::class, function (HealthCheckRegistry $registry): void {
            $path = config('capell.health.disk.path');
            $registry->register(new DiskCapacityHealthCheck(
                is_string($path) && $path !== '' ? $path : storage_path(),
                max(0, (int) config('capell.health.disk.minimum_free_bytes', 1073741824)),
                max(1, (int) config('capell.health.disk.timeout_seconds', 10)),
            ));
            $registry->register(new ActivityMaintenanceLockHealthCheck(resolve(ActivityMaintenanceLock::class)));
            $registry->register(new PackageCacheHealthCheck($this->app));
            $registry->register(new ExtensionFilesHealthCheck($this->app));
            $registry->register(new ExtensionSetupHealthCheck(resolve(ExtensionLifecycleRepository::class)));
        });
        $this->app->singleton(PresentationPresetRegistry::class);
        $this->app->singleton(VendorAssetConditionRegistry::class);
        $this->app->singleton(SiteAccessPolicyRegistry::class);
        $this->app->singleton(PublicPageReadEligibilityRegistry::class);
        $this->app->singleton(PublicListingRegistry::class);
        $this->app->singleton(PublicPageTextRegistry::class);
        $this->app->scoped(PublicPageTextFailures::class);
        $this->app->singleton(PublicReadWithdrawalSteps::class);
        $this->app->scoped(PublicReadEligibilityRevision::class);
        $this->app->scoped(PublicReadEligibilityState::class);
        $this->app->scoped(PublicReadResponseStamps::class);
        $this->app->scoped(
            DatabasePlatformRegistry::class,
            fn (Application $app): DatabasePlatformRegistry => new DatabasePlatformRegistry(
                [
                    $app->make(MySqlDatabasePlatform::class),
                    $app->make(MariaDbDatabasePlatform::class),
                    $app->make(SqliteDatabasePlatform::class),
                    $app->make(PostgresDatabasePlatform::class),
                    ...$app->tagged(DatabasePlatform::TAG),
                ],
                $app->make(DatabaseManager::class),
            ),
        );
        $this->app->scoped(DatabaseBackupDriverRegistry::class, fn (Application $app): DatabaseBackupDriverRegistry => new DatabaseBackupDriverRegistry([
            $app->make(SqliteDatabaseBackupDriver::class),
            $app->make(MySqlDatabaseBackupDriver::class),
            $app->make(PostgresDatabaseBackupDriver::class),
        ]));
        $this->app->singleton(MakerRegistryInterface::class, MakerRegistry::class);
        $this->app->singleton(MakerSafety::class, fn (): MakerSafety => new MakerSafety);
        $this->app->singleton(PluginPackagesFetcher::class);
        $this->app->singleton(MigrationFilesystemInterface::class, MigrationFilesystem::class);
        $this->app->singleton(ProcessFactoryInterface::class, SymfonyProcessFactory::class);
        $this->app->bind(InstallStepRunner::class, static fn (Application $app): InstallStepRunner => $app->make(
            FreshProcessInstallStepRunner::isPossible() ? FreshProcessInstallStepRunner::class : InProcessInstallStepRunner::class,
        ));
        $this->app->singleton(MetricEventRegistry::class);
        $this->app->singleton(MetricCollectorRegistry::class);
        $this->app->singleton(MetricsManager::class);
        $this->app->bindIf(MetricScopeAuthorizer::class, DenyMetricScopeAuthorizer::class);

        return $this;
    }

    private function registerLinkableContentProviders(): self
    {
        /** @var LinkableContentRegistry $registry */
        $registry = $this->app->make(LinkableContentRegistry::class);

        $registry->register(new PageLinkableContentProvider);

        return $this;
    }

    private function registerMakers(): self
    {
        $this->callAfterResolving(MakerRegistryInterface::class, function (MakerRegistryInterface $registry): void {
            foreach ([
                ActionMaker::class,
                DataMaker::class,
                ExtenderMaker::class,
                CoreSchemaMaker::class,
                BlueprintMaker::class,
                PageTypeMaker::class,
                LayoutMaker::class,
                PageBladeComponentMaker::class,
                PageLivewireComponentMaker::class,
                AssetBladeComponentMaker::class,
            ] as $makerClass) {
                $registry->register($this->app->make($makerClass));
            }
        });

        return $this;
    }

    private function registerContentGraphExtractors(): self
    {
        $this->app->tag([
            LayoutContentGraphExtractor::class,
            MediaContentGraphExtractor::class,
            PageContentGraphExtractor::class,
            PageEmbedContentGraphExtractor::class,
            PagePropertyValueContentGraphExtractor::class,
            PageUrlContentGraphExtractor::class,
            SiteContentGraphExtractor::class,
            TermPropertyValueContentGraphExtractor::class,
        ], ContentGraphRegistry::TAG);
        $this->app->tag([IndexPropertyValueReferencesUpgradeStep::class], 'capell.upgrade-steps');

        return $this;
    }

    /**
     * Re-assert morph aliases for page variations once every provider has booted.
     *
     * morphMap() merges, so a package booting later silently takes over a key
     * another package derived the same name for — access-gate and events both
     * derive `event` from class_basename. The loser is left with no alias at
     * all, and getMorphClass() on it throws ClassMorphViolationException, which
     * took out /admin/page-urls entirely.
     */
    private function registerPageVariationMorphAliases(): self
    {
        $this->app->booted(static function (): void {
            CapellCore::ensurePageVariationMorphAliases();
        });

        return $this;
    }

    private function registerModels(): self
    {
        CapellCore::registerModels([
            ActivityBucket::class,
            ActivityVisitor::class,
            AssetAttachment::class,
            Language::class,
            Layout::class,
            Media::class,
            Page::class,
            PageRoleRestriction::class,
            PageUrl::class,
            Site::class,
            SiteDomain::class,
            Theme::class,
            Translation::class,
            Blueprint::class,
            UpgradeLogEntry::class,
        ]);

        CapellCore::registerPageVariation(
            new PageVariationData(
                name: 'page',
                model: Page::class,
            ),
        );

        return $this;
    }

    private function registerProtectedTables(): self
    {
        CapellCore::registerProtectedTable(
            static fn (): string => (new ActivityBucket)->getTable(),
        );
        CapellCore::registerProtectedTable(
            static fn (): string => (new ActivitySourceDay)->getTable(),
        );
        CapellCore::registerProtectedTable(
            static fn (): string => (new ActivitySubjectDay)->getTable(),
        );
        CapellCore::registerProtectedTable(
            static fn (): string => (new ActivityVisitor)->getTable(),
        );
        CapellCore::registerProtectedTable(
            static fn (): string => (new MetricCollectionRun)->getTable(),
        );
        CapellCore::registerProtectedTable(
            static fn (): string => (new MetricDailyRollup)->getTable(),
        );
        CapellCore::registerProtectedTable(
            static fn (): string => (new MetricEvent)->getTable(),
        );

        return $this;
    }

    private function registerActivitySettings(): self
    {
        $this->app->singletonIf(ActivitySettingsReader::class, DefaultActivitySettingsReader::class);
        // A consent manager binds its own provider; Core's honours GPC and DNT and records nothing.
        $this->app->singletonIf(ConsentDecisionProvider::class, DefaultConsentDecisionProvider::class);
        // Without a consent manager no subject has a recorded decision, so held analytics and marketing work is refused.
        $this->app->singletonIf(ConsentDecisionLookup::class, DefaultConsentDecisionLookup::class);
        // Scoped: it memoises the purposes enabled packages declare, which must not outlive a request under Octane.
        $this->app->scopedIf(ConsentSettings::class);

        return $this;
    }

    private function registerMetricSchedule(): self
    {
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->command('capell:metrics:rollup')
                ->dailyAt('00:20')
                ->timezone('UTC')
                ->withoutOverlapping()
                ->onOneServer();

            $schedule->command('capell:activity:rollup')
                ->dailyAt('00:25')
                ->timezone('UTC')
                ->withoutOverlapping()
                ->onOneServer();

            $schedule->command('capell:activity:prune')
                ->dailyAt('00:40')
                ->timezone('UTC')
                ->withoutOverlapping()
                ->onOneServer();

            $schedule->command('capell:activity:prune-visitors')
                ->dailyAt('00:45')
                ->timezone('UTC')
                ->withoutOverlapping()
                ->onOneServer();

            $schedule->command('capell:metrics:prune')
                ->dailyAt('00:50')
                ->timezone('UTC')
                ->withoutOverlapping()
                ->onOneServer();

        });

        return $this;
    }

    private function registerInboundWebhookPruneSchedule(): self
    {
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->command('model:prune', ['--model' => [InboundWebhookEvent::class, IdempotencyKey::class]])
                ->dailyAt('01:30')
                ->timezone('UTC')
                ->withoutOverlapping()
                ->onOneServer();

            // Daily redirect hit counts older than RedirectHitDay::RETENTION_DAYS.
            $schedule->command('model:prune', ['--model' => [RedirectHitDay::class]])
                ->dailyAt('01:35')
                ->timezone('UTC')
                ->withoutOverlapping()
                ->onOneServer();
        });

        return $this;
    }

    /** Home pages that went public with nothing to announce it, such as a scheduled time passing. */
    private function registerSitePublicationMilestoneSchedule(): self
    {
        $this->registerSchedule(function (Schedule $schedule): void {
            RunScheduledCommandInProcess::schedule($schedule, 'capell:sites:record-published')
                ->everyFiveMinutes()
                ->withoutOverlapping(5)
                ->onOneServer();
        });

        return $this;
    }

    private function registerEditorScratchDraftSchedule(): self
    {
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->command('capell:editor-scratch-drafts:prune')
                ->dailyAt('01:00')
                ->timezone('UTC')
                ->withoutOverlapping()
                ->onOneServer();
        });

        return $this;
    }

    /**
     * Every response that consulted public-read rules gets cache lifetimes
     * bounded by their next transition and a validator that includes them.
     * Global, so no controller, feed or API has to remember it.
     */
    private function registerPublicReadResponseCaching(): self
    {
        $kernel = $this->app->make(HttpKernelContract::class);

        if ($kernel instanceof HttpKernel && ! $kernel->hasMiddleware(CapPublicReadResponseCaching::class)) {
            $kernel->pushMiddleware(CapPublicReadResponseCaching::class);
        }

        return $this;
    }

    private function registerPublicReadWithdrawalRetrySchedule(): self
    {
        $this->registerSchedule(function (Schedule $schedule): void {
            // A run killed mid-way must not hold the backstop's lock for the default day.
            RunScheduledCommandInProcess::schedule($schedule, 'capell:public-read:reconcile')
                ->everyMinute()
                ->withoutOverlapping(5)
                ->onOneServer();
        });

        return $this;
    }

    private function registerBackupPruneSchedule(): self
    {
        if (! config('capell-backup.prune_schedule_enabled', false)) {
            return $this;
        }

        $cron = config('capell-backup.prune_schedule_cron', '0 3 * * 1');

        if (! is_string($cron) || trim($cron) === '') {
            return $this;
        }

        $this->registerSchedule(function (Schedule $schedule) use ($cron): void {
            $schedule->command('capell:backup:prune --force')
                ->cron($cron)
                ->withoutOverlapping()
                ->onOneServer();
        });

        return $this;
    }

    /**
     * Gives the doctor evidence that schedule:run is being invoked. Without
     * it a stopped scheduler is invisible: pages still render.
     */
    private function registerSchedulerHeartbeat(): self
    {
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->call(static function (): void {
                resolve(SchedulerHeartbeat::class)->record();
            })
                ->name(SchedulerHeartbeat::SCHEDULE_NAME)
                ->everyFiveMinutes();

            // Proves a worker is taking jobs from each queue in capell.health.queues.
            $schedule->call(static function (): void {
                DispatchQueueHeartbeatsAction::run();
            })
                ->name(QueueHeartbeat::SCHEDULE_NAME)
                ->everyFiveMinutes();
        });

        return $this;
    }

    private function registerHostMonitor(): self
    {
        $this->app->singleton(SchedulerRunRecorder::class);
        $this->app->tag([SchedulerRunRecorder::class], Resettable::TAG);
        $this->app->bind(HostMetricsSource::class, LocalHostMetricsSource::class);
        $this->app->bind(ServerSettingsReader::class, LocalServerSettingsReader::class);
        $this->app->bind(HostBusyGate::class, HostLoadGate::class);

        // Tasks listed in capell.health.host.deferrable_tasks are filtered as the scheduler starts, when every
        // task is registered, and caught up once it has finished, so hosts need no code change.
        Event::listen(ScheduledTaskFinished::class, static function (ScheduledTaskFinished $event): void {
            resolve(DeferrableTaskPolicy::class)->recordRun($event->task);
        });
        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            if ($event->command === 'schedule:run' && resolve(DeferrableTaskPolicy::class)->listed() !== []) {
                ApplyDeferrableTasksAction::run(resolve(Schedule::class));
            }
        });
        Event::listen(CommandFinished::class, static function (CommandFinished $event): void {
            if ($event->command === 'schedule:run' && resolve(DeferrableTaskPolicy::class)->listed() !== []) {
                CatchUpDeferredTasksAction::run(resolve(Schedule::class));
            }
        });

        Event::listen(ScheduledTaskStarting::class, static function (): void {
            resolve(SchedulerRunRecorder::class)->starting();
        });
        Event::listen(ScheduledTaskFinished::class, [SchedulerRunRecorder::class, 'finished']);
        Event::listen(ScheduledTaskFailed::class, [SchedulerRunRecorder::class, 'failed']);

        // A closure, not a command: a command would start another PHP process every minute,
        // which is the cost this monitor exists to expose.
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->call(static function (): void {
                resolve(RecordHostSampleAction::class)->handle();
            })
                ->name('capell:host-monitor-sample')
                ->everyMinute();

            $schedule->call(static function (): void {
                resolve(RollUpHostLoadAction::class)->handle();
            })
                ->name('capell:host-monitor-rollup')
                ->everyFiveMinutes();

            $schedule->call(static function (): void {
                resolve(PruneHostLoadRollupsAction::class)->handle();
            })
                ->name('capell:host-monitor-prune')
                ->dailyAt('03:25');
        });

        return $this;
    }

    /** Commands and queue workers answer nobody, so only a process that serves pages is timed. */
    private function registerSlowPages(): self
    {
        $this->app->singleton(RequestMeter::class);
        $this->app->tag([RequestMeter::class], Resettable::TAG);

        if (! $this->app->runningInConsole()) {
            $this->app->make(RequestMeter::class)->listen($this->app->make(Dispatcher::class));
        }

        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->command('model:prune', ['--model' => [SlowPageDay::class]])
                ->dailyAt('01:40')
                ->timezone('UTC')
                ->withoutOverlapping()
                ->onOneServer();
        });

        return $this;
    }

    private function registerSecurityScanSchedule(): self
    {
        if (config('capell.multi_node', false) === true) {
            // Every node must run this, so no onOneServer() and no shared overlap mutex.
            $this->registerSchedule(function (Schedule $schedule): void {
                RunScheduledCommandInProcess::schedule($schedule, 'capell:security:refresh-node')->everyFiveMinutes();
            });
        }

        if (config('capell.security.scan.scheduled', true) !== true) {
            return $this;
        }

        $this->registerSchedule(function (Schedule $schedule): void {
            $command = 'capell:security:scan --actor=scheduler';
            if (config('capell.security.scan.fix_approved', true) === true) {
                $command .= ' --fix-approved';
            }

            $schedule->command($command)->dailyAt(config('capell.security.scan.at', '04:10'))
                ->withoutOverlapping()->onOneServer();
        });

        return $this;
    }

    private function registerComponentTypes(): self
    {
        foreach (ComponentTypeEnum::cases() as $componentType) {
            /** @var class-string<BackedEnum> $enumClass */
            $enumClass = $componentType->value;
            CapellCore::registerComponents($componentType->name, $enumClass::cases());
        }

        return $this;
    }

    private function registerCoreRenderables(): self
    {
        $registry = $this->app->make(RenderableRegistry::class);

        $registry->register(new RenderableDefinitionData(
            key: LivewirePageComponentEnum::Default->value,
            type: RenderableTypeEnum::Page,
            livewire: LivewirePageComponentEnum::Default->value,
        ));

        foreach (AssetComponentEnum::cases() as $assetComponent) {
            $registry->register(new RenderableDefinitionData(
                key: $assetComponent->value,
                type: RenderableTypeEnum::Asset,
                blade: $assetComponent->bladeView(),
            ));
        }

        return $this;
    }

    private function registerTypes(): self
    {
        // Core's own subjects go through the package surface registrar, the same
        // entry point a third-party package uses. Registering them directly would
        // let core drift away from the contract it publishes — the registrar is
        // what keeps subject registration and page-type registration in step.
        $surface = resolve(PackageSurfaceRegistrar::class);

        foreach (CoreBlueprintSubjects::descriptors() as $subject) {
            $surface->blueprintSubject($subject);
        }

        return $this;
    }

    private function registerAssets(): self
    {
        foreach (AssetEnum::cases() as $asset) {
            CapellCore::registerAsset(
                new AssetData(
                    name: $asset->name,
                    model: $asset->getModel(),
                    label: fn (): string => (string) __('capell::generic.page'),
                    icon: fn (): string|BackedEnum => config('capell-admin.assets.page.icon', 'heroicon-o-rectangle-stack'),
                    hasTranslations: $asset->hasTranslations(),
                ),
            );
        }

        return $this;
    }

    private function registerDiscoverableComponents(): self
    {
        CapellCore::registerDiscoverableComponents(in: resource_path('views/components/capell'), for: 'capell');

        return $this;
    }

    private function dispatchServingEvent(): self
    {
        event(new ServingCapell);

        return $this;
    }

    private function registerPublishCommands(): self
    {
        $this->publishes([
            $this->package->basePath('/../publishes/config/') => config_path(),
        ], 'capell-core-config');

        return $this;
    }

    private function registerConfigSettings(): self
    {
        $this->app->make(SettingsBootstrapper::class)->bootstrap();

        return $this;
    }

    private function registerThemeRuntime(): self
    {
        $this->app->singleton(ThemeRegistry::class);
        $this->app->singleton(PagePresentationRegistry::class);
        $this->app->singleton(WidgetPresentationRegistry::class);
        $this->app->singleton(ThemeTokenStore::class);
        $this->app->scoped(ThemeRuntimeSettings::class, ThemeStudioSettings::class);
        $this->app->singleton(
            ThemePreviewSigner::class,
            fn (): ThemePreviewSigner => new ThemePreviewSigner(config('app.key', 'capell-theme')),
        );
        $this->app->scoped(ThemePreviewContext::class, fn (): ThemePreviewContext => ThemePreviewContext::none());

        $this->surface()->settingsClass(ThemeStudioSettings::group(), ThemeStudioSettings::class);

        $this->callAfterResolving(Router::class, function (Router $router): void {
            $this->registerThemePreviewMiddleware($router);
        });

        return $this;
    }

    private function registerDeprecatedHttpSurfaceMiddleware(): self
    {
        $this->callAfterResolving(Router::class, static function (Router $router): void {
            $router->aliasMiddleware(DeprecatedHttpSurface::ALIAS, DeprecatedHttpSurface::class);
        });

        return $this;
    }

    private function registerMultiNodeUploadGuard(): self
    {
        $this->callAfterResolving(Router::class, static function (Router $router): void {
            $router->pushMiddlewareToGroup('web', EnsureMultiNodeUploadsUseSharedStorage::class);
        });

        return $this;
    }

    private function registerThemePreviewMiddleware(Router $router): void
    {
        if ($this->themePreviewMiddlewareRegistered) {
            return;
        }

        $router->pushMiddlewareToGroup('web', ResolveThemePreviewContext::class);
        $this->themePreviewMiddlewareRegistered = true;
    }

    private function registerOptimization(): self
    {
        // Deliberately registered without a `clear:` command. Every other
        // Laravel cache degrades to "slower" when optimize:clear runs, but this
        // one gates HTTP boot, so clearing it takes the site down until someone
        // rebuilds it by hand — and install/upgrade both call optimize:clear.
        // `optimize` still overwrites it; removing it stays possible, but only
        // via the explicit capell:package-cache:clear command.
        $this->optimizes(
            optimize: PackageCacheCommand::class,
            key: 'capell-package-manifests',
        );

        $this->optimizes(
            optimize: CacheComponentsCommand::class,
            clear: CacheComponentsCommand::class,
            key: 'capell-components-cache',
        );

        return $this;
    }

    private function registerLockdownStore(): self
    {
        $this->app->singleton(LockdownStore::class);
        $this->app->tag([LockdownStore::class], Resettable::TAG);
        $this->app->singleton(LockdownStaticCacheSwitcher::class);

        return $this;
    }

    private function registerRedirectBehavior(): self
    {
        $this->app->singleton(PageUrlRedirectHitRecorder::class);

        $redirectResolverContract = RedirectResolver::class;

        $this->app->singleton(
            $redirectResolverContract,
            PageUrlRedirectResolver::class,
        );

        Event::listen(PageSaved::class, [CreateRedirectsForChangedPageUrls::class, 'handle']);
        Event::listen(PageUrlsRewritten::class, [CreateRedirectsForChangedPageUrls::class, 'handleUrlRewrite']);
        Event::listen(PageSaved::class, [SyncPromotedPropertyFieldsOnPageSaved::class, 'handle']);
        Event::listen(PublicReadEligibilityChanged::class, [WithdrawPublicReadProjectionsOnEligibilityChanged::class, 'handle']);

        return $this;
    }

    private function configureMailMarkdownLogo(): self
    {
        // Resolving the logo reads the default site, so it waits for the first
        // markdown mail header render instead of probing the database at boot.
        View::composer('mail::header', static function (): void {
            ConfigureMailMarkdownLogoAction::run();
        });

        return $this;
    }

    private function registerSettingsSchemaRegistry(): self
    {
        $this->app->singleton(
            SettingsSchemaRegistry::class,
            fn (): SettingsSchemaRegistry => new SettingsSchemaRegistry,
        );

        return $this;
    }

    private function registerTranslationEvents(): self
    {
        Event::listen('eloquent.creating: ' . Translation::class, PageTranslationCreatingListener::class);
        Event::listen('eloquent.saving: ' . Translation::class, PageTranslationSavingListener::class);
        Event::listen('eloquent.saved: ' . Translation::class, PageTranslationSavedListener::class);
        Event::listen('eloquent.deleted: ' . Translation::class, PageTranslationDeletedListener::class);
        Event::listen('eloquent.deleted: ' . Translation::class, [ReindexPropertyReferencesOnCascadeListener::class, 'translationDeleted']);
        Event::listen('eloquent.deleting: ' . PropertyDefinition::class, [ReindexPropertyReferencesOnCascadeListener::class, 'definitionDeleting']);
        CapellCore::subscriberManager()->subscribe(RebuildContentGraphOnPageRollbackSubscriber::class);

        return $this;
    }
}
