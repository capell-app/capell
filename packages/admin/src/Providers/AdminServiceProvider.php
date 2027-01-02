<?php

declare(strict_types=1);

namespace Capell\Admin\Providers;

use Capell\Admin\Actions\CreateDefaultPagesAction;
use Capell\Admin\Actions\Media\StoreAdminUploadedFilesAction;
use Capell\Admin\Actions\Media\ValidateAdminUploadStateAction;
use Capell\Admin\Actions\Notifications\ResolveDefaultPackageOperationRecipientsAction;
use Capell\Admin\Actions\Pages\TellPageDraftScheduleStoppedAction;
use Capell\Admin\Actions\SlowPages\ResolveSlowPageRecipientsAction;
use Capell\Admin\Actions\SlowPages\SendSlowPagesEmailAction;
use Capell\Admin\Actions\Users\ListAdminTranslationLocalesAction;
use Capell\Admin\Console\Commands\CacheConfiguratorsCommand;
use Capell\Admin\Console\Commands\CacheWidgetsCommand;
use Capell\Admin\Console\Commands\ClearBinCommand;
use Capell\Admin\Console\Commands\ClearCacheCommand;
use Capell\Admin\Console\Commands\ClearConfiguratorsCacheCommand;
use Capell\Admin\Console\Commands\ClearWidgetsCacheCommand;
use Capell\Admin\Console\Commands\InstallCommand;
use Capell\Admin\Console\Commands\PruneAdminUploadGrantsCommand;
use Capell\Admin\Console\Commands\PublishDuePageDraftsCommand;
use Capell\Admin\Console\Commands\PublishResourcesCommand;
use Capell\Admin\Console\Commands\RefreshReportFindingsCommand;
use Capell\Admin\Console\Commands\RepairComposerDriftCommand;
use Capell\Admin\Console\Commands\SendUpgradeSummaryNotificationCommand;
use Capell\Admin\Console\Commands\SetupCommand;
use Capell\Admin\Console\Commands\SyncPermissionsCommand;
use Capell\Admin\Console\Commands\UserAccessCommand;
use Capell\Admin\Console\Commands\ValidateThemesCommand;
use Capell\Admin\Contracts\Backup\PageExporter;
use Capell\Admin\Contracts\Bridges\UserResourceBridge;
use Capell\Admin\Contracts\Cache\StaticSiteGenerationDispatcher;
use Capell\Admin\Contracts\Dashboard\ContentHealthDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardAlertContributor;
use Capell\Admin\Contracts\Dashboard\DashboardAnalyticsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Contracts\Dashboard\DashboardKpiContributor;
use Capell\Admin\Contracts\Dashboard\DashboardPageLanguageMatcher;
use Capell\Admin\Contracts\Dashboard\DashboardPageRankingProvider;
use Capell\Admin\Contracts\Dashboard\DashboardVisitorsProvider;
use Capell\Admin\Contracts\Dashboard\DashboardWorkDataProvider;
use Capell\Admin\Contracts\Dashboard\MyWorkQueueDataProvider;
use Capell\Admin\Contracts\Dashboard\RecentlyPublishedDataProvider;
use Capell\Admin\Contracts\Dashboard\SiteStatsDataProvider;
use Capell\Admin\Contracts\DashboardReports\ActivityTrailQueryProvider;
use Capell\Admin\Contracts\DashboardSettingsContributor;
use Capell\Admin\Contracts\Diagnostics\SiteHealthReportExtender;
use Capell\Admin\Contracts\Diagnostics\SiteHealthWidget;
use Capell\Admin\Contracts\EnumPresentationContributor;
use Capell\Admin\Contracts\Extenders\PageAuthoringValidator;
use Capell\Admin\Contracts\Extenders\PageEditExtender;
use Capell\Admin\Contracts\Extenders\PageExportExtender;
use Capell\Admin\Contracts\Extenders\PageTableExtender;
use Capell\Admin\Contracts\Extenders\PublishPanelExtender;
use Capell\Admin\Contracts\Extensions\ExtensionRemovalCoordinator;
use Capell\Admin\Contracts\Extensions\ExtensionTableDataSource;
use Capell\Admin\Contracts\Media\AdminMediaFieldFactory;
use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Contracts\RegistryInspectorInterface;
use Capell\Admin\Contracts\Support\FlagIconRenderer as FlagIconRendererContract;
use Capell\Admin\Data\AdminAssetData;
use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Data\AdminZoneContextData;
use Capell\Admin\Data\AdminZoneContributionData;
use Capell\Admin\Data\Dashboard\DashboardAnalyticsSnapshotData;
use Capell\Admin\Data\ImportEntryData;
use Capell\Admin\Data\Reports\ReportDefinitionData;
use Capell\Admin\Enums\AdminAssetEnum;
use Capell\Admin\Enums\AdminNotificationGroupEnum;
use Capell\Admin\Enums\AdminSurfaceContributionType;
use Capell\Admin\Enums\AdminZone;
use Capell\Admin\Enums\CacheEnum;
use Capell\Admin\Enums\DashboardEnum;
use Capell\Admin\Enums\DashboardRegionEnum;
use Capell\Admin\Enums\DashboardWidgetSectionEnum;
use Capell\Admin\Enums\FilamentWidgetEnum;
use Capell\Admin\Enums\NotificationChannelEnum;
use Capell\Admin\Enums\NotificationFrequencyEnum;
use Capell\Admin\Enums\PageEnum;
use Capell\Admin\Enums\ReportHomeEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Enums\TransferDownloadEnum;
use Capell\Admin\Events\ServingAdmin;
use Capell\Admin\Exceptions\PanelTopologyRefreshRequiredException;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Actions\Users\ImpersonateAction;
use Capell\Admin\Filament\Components\Forms\CapellSelect;
use Capell\Admin\Filament\Components\Forms\FileUpload as AdminFileUpload;
use Capell\Admin\Filament\Components\Forms\SpatieMediaLibraryFileUpload as AdminSpatieMediaLibraryFileUpload;
use Capell\Admin\Filament\Imports\RedirectImporter;
use Capell\Admin\Filament\ListKit\Widgets\ListKitChartWidget;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Filament\Livewire\PageScratchDraftPanel;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Livewire\SuggestedRedirectsTable;
use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Filament\Pages\Extensions\Tables\ExtensionsTable;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Filament\Pages\MyNotificationsPage;
use Capell\Admin\Filament\Pages\NotificationSettingsPage;
use Capell\Admin\Filament\Pages\ReportProblemPage;
use Capell\Admin\Filament\Pages\Reports\AccessibilityReadinessReport;
use Capell\Admin\Filament\Pages\Reports\DemoInstallHealthReport;
use Capell\Admin\Filament\Pages\Reports\PackageReadinessReport;
use Capell\Admin\Filament\Pages\Reports\PublicRenderSafetyReport;
use Capell\Admin\Filament\Pages\Reports\PublishingReadinessReport;
use Capell\Admin\Filament\Pages\SettingsListPage;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Filament\Resources\Pages\Tables\PagesTable;
use Capell\Admin\Filament\Resources\Redirects\Pages\ManageRedirects;
use Capell\Admin\Filament\Resources\Redirects\RedirectResource;
use Capell\Admin\Filament\Settings\AdminSettingsSchema;
use Capell\Admin\Filament\Settings\Contributors\AdminDashboardSettingsContributor;
use Capell\Admin\Filament\Settings\CoreSettingsSchema;
use Capell\Admin\Filament\Settings\Schemas\DashboardSettingsSchema;
use Capell\Admin\Filament\Settings\ThemeStudioSettingsSchema;
use Capell\Admin\Filament\Support\Tables\OneActionEmptyState;
use Capell\Admin\Filament\Widgets\CardsFilamentWidget;
use Capell\Admin\Filament\Widgets\ContentFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsInsightsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsOverviewFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsRecentActivityFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\AnalyticsTrendFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\CapellAccountFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\CapellInfoFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardAlertsFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardApprovalsTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardKpisFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardRecentChangesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardScheduledPublishingTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTopPagesTable;
use Capell\Admin\Filament\Widgets\Dashboard\DashboardTrafficChart;
use Capell\Admin\Filament\Widgets\Dashboard\FirstRunChecklistFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\HostLoadAttentionFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\HowItWentFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\ListPagesFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\NeedsAttentionFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\RecentActivityFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\SecurityAttentionFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\SiteStatsOverviewFilamentWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\ApprovalsWidget;
use Capell\Admin\Filament\Widgets\Dashboard\WorkFirst\PersonalDraftsWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionActionsFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionDependencyGraphFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionDiagnosticsFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionHealthFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionRuntimeCompatibilityFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionStatsOverviewFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\ExtensionUpdateReadinessFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\InstalledExtensionsFilamentWidget;
use Capell\Admin\Filament\Widgets\Extensions\RecentlyChangedExtensionsFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioAdvancedFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioLaunchReadinessFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioQuickActionsFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioTimelineFilamentWidget;
use Capell\Admin\Filament\Widgets\MarketingStudio\MarketingStudioWorkQueueFilamentWidget;
use Capell\Admin\Http\Middleware\AuthorisePeekPreview;
use Capell\Admin\Http\Middleware\EnsureInstalledPanelAvailable;
use Capell\Admin\Http\Responses\RenderAdminProblemPage;
use Capell\Admin\Listeners\AdminUploadGrantTransactionListener;
use Capell\Admin\Listeners\GrantPanelAccessToInstallUser;
use Capell\Admin\Listeners\KeepAccountLinksOnKnownAddresses;
use Capell\Admin\Listeners\OpenHomepageEditorOnSignIn;
use Capell\Admin\Listeners\RecordNotificationChannelResult;
use Capell\Admin\Listeners\RememberPageUrlRewriteForPrompt;
use Capell\Admin\Listeners\RevokePendingInvitation;
use Capell\Admin\Listeners\SendPasswordChangedNotification;
use Capell\Admin\Livewire\Header\AdminTools;
use Capell\Admin\Livewire\Header\AdminWorkspaceSwitcher;
use Capell\Admin\Livewire\Header\NavigationTree;
use Capell\Admin\Livewire\InfoBanner;
use Capell\Admin\Macros\Database\BuilderMacros;
use Capell\Admin\Macros\Filament\ActionMacros;
use Capell\Admin\Macros\Filament\ColorPickerMacro;
use Capell\Admin\Macros\Filament\ColumnMacros;
use Capell\Admin\Macros\Filament\ComponentMacro;
use Capell\Admin\Macros\Filament\FieldMacro;
use Capell\Admin\Macros\Filament\HelperCountTextMacro;
use Capell\Admin\Macros\Filament\RepeaterMacro;
use Capell\Admin\Macros\Filament\SchemaMacro;
use Capell\Admin\Macros\Filament\SelectMacro;
use Capell\Admin\Macros\Filament\TestableMacro;
use Capell\Admin\Macros\Filament\TextInputMacro;
use Capell\Admin\Observers\LayoutObserver as AdminLayoutObserver;
use Capell\Admin\Observers\PageObserver as AdminPageObserver;
use Capell\Admin\Policies\ActivityPolicy;
use Capell\Admin\Policies\BlockTemplatePolicy;
use Capell\Admin\Policies\BlueprintPolicy;
use Capell\Admin\Policies\InboundWebhookEventPolicy;
use Capell\Admin\Policies\LanguagePolicy;
use Capell\Admin\Policies\LayoutPolicy;
use Capell\Admin\Policies\MediaPolicy;
use Capell\Admin\Policies\PagePolicy;
use Capell\Admin\Policies\RedirectPolicy;
use Capell\Admin\Policies\SiteDomainPolicy;
use Capell\Admin\Policies\SitePolicy;
use Capell\Admin\Policies\ThemePolicy;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\Activity\ActivityResourceLinkRegistry;
use Capell\Admin\Support\Activity\AdminActivitySettingsReader;
use Capell\Admin\Support\Activity\EventSourcedActivityRevertHandler;
use Capell\Admin\Support\AdminEventRegistry;
use Capell\Admin\Support\AdminEventRouter;
use Capell\Admin\Support\AdminResourceResolver;
use Capell\Admin\Support\AdminRuntimeActivator;
use Capell\Admin\Support\AdminSurfaceContributionCache;
use Capell\Admin\Support\AdminSurfaceContributionRegistry;
use Capell\Admin\Support\AdminZoneRegistry;
use Capell\Admin\Support\Agent\AgentAdminAuthorization;
use Capell\Admin\Support\Agent\AgentAdminConfirmationStore;
use Capell\Admin\Support\Agent\AgentAdminPropertyValuePresenter;
use Capell\Admin\Support\Agent\AgentAdminToolInvocationService;
use Capell\Admin\Support\Agent\AgentAdminToolRegistry;
use Capell\Admin\Support\Agent\AgentPageReadinessWidget;
use Capell\Admin\Support\Backup\NullPageExporter;
use Capell\Admin\Support\Bin\Bin;
use Capell\Admin\Support\Bridges\AdminBridgeRegistrar;
use Capell\Admin\Support\Bridges\AdminBridgeRegistry;
use Capell\Admin\Support\Bridges\AdminNotificationPreferencesUserResourceBridge;
use Capell\Admin\Support\Cache\UnavailableStaticSiteGenerationDispatcher;
use Capell\Admin\Support\CapellAdminManager;
use Capell\Admin\Support\ContentGraph\SharedDeleteImpact;
use Capell\Admin\Support\Dashboard\AdminDashboardDataRequestCache;
use Capell\Admin\Support\Dashboard\Alerts\ContentDashboardAlertContributor;
use Capell\Admin\Support\Dashboard\Alerts\HealthDashboardAlertContributor;
use Capell\Admin\Support\Dashboard\Alerts\UpdatesDashboardAlertContributor;
use Capell\Admin\Support\Dashboard\DashboardFilamentWidgetRegistry;
use Capell\Admin\Support\Dashboard\DefaultDashboardAnalyticsDataProvider;
use Capell\Admin\Support\Dashboard\DefaultSiteStatsDataProvider;
use Capell\Admin\Support\Dashboard\NativeDashboardPageLanguageMatcher;
use Capell\Admin\Support\Dashboard\NullContentHealthDataProvider;
use Capell\Admin\Support\Dashboard\NullDashboardPageRankingProvider;
use Capell\Admin\Support\Dashboard\NullDashboardVisitorsProvider;
use Capell\Admin\Support\Dashboard\NullDashboardWorkDataProvider;
use Capell\Admin\Support\Dashboard\NullMyWorkQueueDataProvider;
use Capell\Admin\Support\Dashboard\NullRecentlyPublishedDataProvider;
use Capell\Admin\Support\Dashboard\OverviewStatRegistry;
use Capell\Admin\Support\Dashboard\PageReviewApprovalsDataProvider;
use Capell\Admin\Support\DashboardReports\NullActivityTrailQueryProvider;
use Capell\Admin\Support\Diagnostics\Checks\AdminPanelUserRoleCheck;
use Capell\Admin\Support\Diagnostics\Checks\AdminRouteOwnershipCheck;
use Capell\Admin\Support\Diagnostics\Checks\AdminUserAccessCheck;
use Capell\Admin\Support\Diagnostics\Checks\EarlierUserNameCheck;
use Capell\Admin\Support\Diagnostics\Checks\HostAccountPolicyCheck;
use Capell\Admin\Support\Diagnostics\Checks\PeopleCanWorkCheck;
use Capell\Admin\Support\Diagnostics\Checks\StoredPeopleCheck;
use Capell\Admin\Support\Diagnostics\CopiedPageTextSiteHealthReportExtender;
use Capell\Admin\Support\Diagnostics\ExtensionHealthSiteHealthWidget;
use Capell\Admin\Support\Diagnostics\HostLoadSiteHealthReportExtender;
use Capell\Admin\Support\Diagnostics\NotificationsSiteHealthReportExtender;
use Capell\Admin\Support\Diagnostics\PagesOutOfReachSiteHealthReportExtender;
use Capell\Admin\Support\Diagnostics\PageTreeSiteHealthReportExtender;
use Capell\Admin\Support\Diagnostics\PeopleSiteHealthReportExtender;
use Capell\Admin\Support\Diagnostics\RegisteredChecksSiteHealthReportExtender;
use Capell\Admin\Support\Diagnostics\RegistryInspector;
use Capell\Admin\Support\Diagnostics\ServerSettingsSiteHealthReportExtender;
use Capell\Admin\Support\Diagnostics\SlowPagesSiteHealthReportExtender;
use Capell\Admin\Support\Editor\StoredHtml\TypedText;
use Capell\Admin\Support\Editor\TinyMceFiles;
use Capell\Admin\Support\Embedded\CapellScreen;
use Capell\Admin\Support\Enums\CoreEnumPresentationContributor;
use Capell\Admin\Support\Enums\EnumPresentationRegistry;
use Capell\Admin\Support\Extensions\AdminContributionReceiptPreparer;
use Capell\Admin\Support\Extensions\ExtensionManagementSurfaceRegistry;
use Capell\Admin\Support\Extensions\ExtensionOperationsRequestCache;
use Capell\Admin\Support\Extensions\ExtensionPageRegistry;
use Capell\Admin\Support\Extensions\ExtensionsPageActionRegistry;
use Capell\Admin\Support\Extensions\InRequestExtensionRemovalCoordinator;
use Capell\Admin\Support\Icons\FlagIconRenderer;
use Capell\Admin\Support\Impersonation\GuardedImpersonateManager;
use Capell\Admin\Support\Impersonation\ImpersonationCeiling;
use Capell\Admin\Support\ImportEntryRegistry;
use Capell\Admin\Support\Install\AdminInstallState;
use Capell\Admin\Support\Install\AdminPermissionSynchronizer;
use Capell\Admin\Support\Install\FilamentAdminPanelUrlResolver;
use Capell\Admin\Support\Install\FilamentExtensionFiles;
use Capell\Admin\Support\InstalledPanelRuntime;
use Capell\Admin\Support\Interceptors\Blueprints\Pages\DefaultPageBlueprintInterceptor;
use Capell\Admin\Support\Interceptors\Blueprints\Pages\HomePageBlueprintInterceptor;
use Capell\Admin\Support\Interceptors\Blueprints\Pages\MaintenancePageBlueprintInterceptor;
use Capell\Admin\Support\Interceptors\Blueprints\Pages\NotFoundPageBlueprintInterceptor;
use Capell\Admin\Support\Interceptors\Blueprints\Pages\SystemPageBlueprintInterceptor;
use Capell\Admin\Support\Livewire\ContainedHandleComponents;
use Capell\Admin\Support\Livewire\ContainWidgetRenderFailure;
use Capell\Admin\Support\Livewire\FilesOfOneSave;
use Capell\Admin\Support\Livewire\LivewireSiteScope;
use Capell\Admin\Support\Livewire\ReplaceResourcePageView;
use Capell\Admin\Support\Livewire\SayPagesAreBusy;
use Capell\Admin\Support\Livewire\SayWhyItFailed;
use Capell\Admin\Support\Livewire\ShortCircuitingPersistentMiddleware;
use Capell\Admin\Support\Livewire\ShowUnplacedMessages;
use Capell\Admin\Support\Livewire\StoppedSave;
use Capell\Admin\Support\Livewire\WaitBeforeChanging;
use Capell\Admin\Support\Locale\SiteOwnLocale;
use Capell\Admin\Support\Makers\AdminBladeComponentMaker;
use Capell\Admin\Support\Makers\AdminConfiguratorMaker;
use Capell\Admin\Support\Makers\FilamentWidgetMaker;
use Capell\Admin\Support\MarketingStudio\MarketingStudioActionRegistry;
use Capell\Admin\Support\Media\AdminUploadDeletion;
use Capell\Admin\Support\Media\AdminUploadGrantRepository;
use Capell\Admin\Support\Media\LegacyAwareAdminMediaFieldFactory;
use Capell\Admin\Support\Media\MediaDuplicateIndex;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Admin\Support\Navigation\AdminNavigationBadgeCountCache;
use Capell\Admin\Support\Navigation\AdminNavigationOrganiser;
use Capell\Admin\Support\Navigation\NavigationGroupResolver;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\Channels\SlackChannel;
use Capell\Admin\Support\Notifications\NotificationBell;
use Capell\Admin\Support\Notifications\NotificationChannelRegistry;
use Capell\Admin\Support\Notifications\SelectionOutcome;
use Capell\Admin\Support\Notifications\SlackConnection;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Admin\Support\Pages\DefaultPageTableStatusResolver;
use Capell\Admin\Support\Pages\PageAddressReasons;
use Capell\Admin\Support\Pages\PageOpeningPreference;
use Capell\Admin\Support\Pages\PageUrlRewritePromptState;
use Capell\Admin\Support\Pages\ResourcePageViewRegistry;
use Capell\Admin\Support\PaletteRequestState;
use Capell\Admin\Support\Panels\LatePanels;
use Capell\Admin\Support\Permissions\AdminRoleTemplatePermissions;
use Capell\Admin\Support\Permissions\EmbeddedExtensionPermissions;
use Capell\Admin\Support\Permissions\HostAccountPolicies;
use Capell\Admin\Support\Properties\PropertyConstraintPageAuthoringValidator;
use Capell\Admin\Support\ProvenanceRouteCollection;
use Capell\Admin\Support\Publish\WorkflowPublishPanelExtender;
use Capell\Admin\Support\Redirects\RedirectHealthRequestCache;
use Capell\Admin\Support\Reports\ReportRegistry;
use Capell\Admin\Support\Routing\AdminFrontendRouteReservationContributor;
use Capell\Admin\Support\Schemas\AdminSchemaExtensionPipeline;
use Capell\Admin\Support\Security\ScopedPeekPreviewTokens;
use Capell\Admin\Support\Security\ShieldPanelUserDefault;
use Capell\Admin\Support\Shield\RolePermissionCeiling;
use Capell\Admin\Support\SlowPages\AdminScreenRequestSubject;
use Capell\Admin\Support\Subscribers\ActAsOwnerEventSubscriber;
use Capell\Admin\Support\Subscribers\AdminConfiguratorsSubscriber;
use Capell\Admin\Support\Themes\ThemeLibraryRuntime;
use Capell\Admin\Support\Transfers\TransferOrigins;
use Capell\Admin\Support\Upgrade\GiveSiteToRolesStoredWithoutOneStep;
use Capell\Admin\Support\Upgrade\InvalidateCachedLivewireSnapshotsStep;
use Capell\Admin\Support\Upgrade\RefreshAdminPanelUpgradeTask;
use Capell\Admin\Support\Upgrade\RepairCopiedPageTextStep;
use Capell\Admin\Support\Upgrade\RequireRecordedRouteCacheStep;
use Capell\Admin\Support\UserMenu\UserMenuItemRegistry;
use Capell\Admin\Support\UserMenu\UserMenuItemResolver;
use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Admin\Support\Widgets\WidgetDiscovery;
use Capell\Admin\Support\Workspace\AdminWorkspaceNavigator;
use Capell\Admin\Support\Workspace\AdminWorkspacePreferenceStore;
use Capell\Admin\Support\Workspace\AdminWorkspaceRegistry;
use Capell\Core\Contracts\ActivitySettingsReader;
use Capell\Core\Contracts\AdminExtensionFiles;
use Capell\Core\Contracts\AdminPanelUrlResolver;
use Capell\Core\Contracts\AdminPermissionSynchronizer as AdminPermissionSynchronizerContract;
use Capell\Core\Contracts\AdminResourceResolver as AdminResourceResolverContract;
use Capell\Core\Contracts\Diagnostics\NamesRequestSubject;
use Capell\Core\Contracts\DoctorCheck;
use Capell\Core\Contracts\Extensions\PreparesExtensionContributionReceipts;
use Capell\Core\Contracts\FrontendRouteReservationContributor;
use Capell\Core\Contracts\Makers\MakerRegistryInterface;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Redirects\RedirectUrlRecorder;
use Capell\Core\Enums\BlueprintSubjectEnum;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Events\DatabaseSchemaChanged;
use Capell\Core\Events\InstalledRuntimeRefreshed;
use Capell\Core\Events\InstallUserCreated;
use Capell\Core\Events\PageDraftScheduleStopped;
use Capell\Core\Events\PageUrlsRewritten;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\BlockTemplate;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\InboundWebhookEvent;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Providers\CapellServiceProvider;
use Capell\Core\Settings\CoreSettings;
use Capell\Core\Support\Assets\FinishedStylesheetRegistry;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptContext;
use Capell\Core\Support\Extensions\ExtensionContributionReceiptRegistry;
use Capell\Core\Support\Extensions\ExtensionOrderingAudit;
use Capell\Core\Support\Extensions\ExtensionPosition;
use Capell\Core\Support\Install\ApplicationInstallation;
use Capell\Core\Support\Install\FilamentThemeViteConfig;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\InstalledRuntimeLifecycle;
use Capell\Core\Support\Packages\PackageSurfaceRegistrar;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Redirects\PageUrlRedirectUrlRecorder;
use Capell\Core\Support\Scheduling\RunScheduledCommandInProcess;
use Capell\Core\Support\Settings\SettingsGroupMetadata;
use Capell\Core\ThemeStudio\Settings\ThemeStudioSettings;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ImportAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Schema;
use Filament\Support\Assets\AlpineComponent;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Components\Component as SupportComponent;
use Filament\Support\Components\ComponentManager;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Icons\Heroicon;
use Filament\Support\Livewire\Partials\DataStoreOverride;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

use function Livewire\after;
use function Livewire\before;

use Livewire\Component as LivewireComponent;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\Mechanisms\DataStore;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use Livewire\Mechanisms\HandleComponents\HandleComponents;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Livewire\Mechanisms\HandleSynths\HandleSynths;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;

use function Livewire\on;

use LogicException;
use Override;
use Pboivin\FilamentPeek\Support\Cache as PeekPreviewTokens;
use ReflectionClass;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\LaravelPackageTools\Package;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Spatie\Permission\PermissionRegistrar;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\ImpersonateManager;
use Throwable;

class AdminServiceProvider extends AbstractPackageServiceProvider
{
    public const string CSS_LAYER_ORDER_ASSET_ID = 'admin-layer-order';

    /** Capell's own elements, for every panel that shows them. */
    public const string CSS_ADMIN_ASSET_ID = 'capell-admin';

    /** Filament's own elements, for Capell's panel and never an application's. */
    public const string CSS_PANEL_ASSET_ID = 'capell-panel';

    /**
     * Livewire's nesting limit for admin component updates. Rich text nests a block per level: a table cell typed
     * into through the Replicate form is 17 segments, and a link inside a list inside a blockquote needs more, so
     * the limit leaves room for roughly thirteen levels of rich-text blocks under the form's own prefix.
     */
    public const int MIN_LIVEWIRE_NESTING_DEPTH = 32;

    /** How many parts of a page Livewire takes in one request since it raised its own default from 20. */
    public const int LIVEWIRE_MAX_COMPONENTS = 200;

    public static string $name = 'capell-admin';

    public static string $packageName = 'capell-app/admin';

    /** The host's configured limit as an integer; env() hands back a numeric string. Null means no limit. */
    public static function hostNestingDepth(mixed $configured): ?int
    {
        return is_numeric($configured) ? (int) $configured : null;
    }

    /**
     * A published config/livewire.php keeps the 20 that Livewire once set itself, and a dashboard with more parts than
     * that shows an error instead of loading. A number a host chose for itself stays.
     */
    public static function maxComponents(mixed $configured): mixed
    {
        return is_numeric($configured) && (int) $configured === 20 ? self::LIVEWIRE_MAX_COMPONENTS : $configured;
    }

    /** The limit for a component update: admin components get at least the minimum, others keep the host's. */
    public static function nestingDepthFor(?int $hostDepth, bool $isAdmin): ?int
    {
        return $hostDepth === null || ! $isAdmin ? $hostDepth : max($hostDepth, self::MIN_LIVEWIRE_NESTING_DEPTH);
    }

    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasViews('capell-admin')
            ->hasCommands([
                CacheWidgetsCommand::class,
                CacheConfiguratorsCommand::class,
                ClearWidgetsCacheCommand::class,
                ClearCacheCommand::class,
                ClearConfiguratorsCacheCommand::class,
                InstallCommand::class,
                PublishResourcesCommand::class,
                ClearBinCommand::class,
                PruneAdminUploadGrantsCommand::class,
                PublishDuePageDraftsCommand::class,
                RefreshReportFindingsCommand::class,
                UserAccessCommand::class,
                RepairComposerDriftCommand::class,
                SendUpgradeSummaryNotificationCommand::class,
                SetupCommand::class,
                SyncPermissionsCommand::class,
                ValidateThemesCommand::class,
            ])
            ->hasConfigFile(['capell-admin'])
            ->hasTranslations()
            ->hasMigrations(CapellAdmin::getMigrations())
            ->hasRoutes(['web', 'agent']);

        $this->optimizes(
            optimize: CacheConfiguratorsCommand::class,
            clear: ClearConfiguratorsCacheCommand::class,
            key: 'capell-admin-configurators',
        );

        $this->optimizes(
            optimize: CacheWidgetsCommand::class,
            clear: ClearWidgetsCacheCommand::class,
            key: 'capell-admin-widgets',
        );
    }

    #[Override]
    public function packageRegistered(): void
    {
        // Livewire's listeners capture the mechanism when the application boots, so a
        // late registration would leave updates unguarded. Checked here, after the
        // bindings are made, so re-running registeringPackage() on a booted app stays valid.
        throw_if(
            $this->app->isBooted() && ! $this->lateRegistrationIsInstallingPackages(),
            LogicException::class,
            'The admin package must be registered before the application boots so Livewire updates honour middleware responses.',
        );
    }

    #[Override]
    public function registeringPackage(): void
    {
        // Filament builds panels while its routes boot, before this provider's
        // translation boot step. An early lookup otherwise caches an empty group.
        $this->loadTranslationsFrom(__DIR__ . '/../../resources/lang', 'capell-admin');

        // Composer's package manifest is alphabetical, so Admin can be
        // registered before Core even though every Admin surface depends on
        // Core's contribution registrar and receipt contract.
        if (! $this->app->providerIsLoaded(CapellServiceProvider::class)) {
            $this->app->register(CapellServiceProvider::class);
        }

        parent::registeringPackage();

        // Shield may register before or after this provider, and its config merge only fills missing
        // keys, so Capell's panel user default is settled once every provider has registered.
        $applyShieldDefault = fn () => $this->app->make(ApplicationInstallation::class)->whenInstalled(static function (): void {
            resolve(ShieldPanelUserDefault::class)->apply(config_path('filament-shield.php'));
        });
        if ($this->app->isBooted()) {
            $applyShieldDefault();
        } else {
            $this->app->booting($applyShieldDefault);
        }

        // Native make() and legacy factories use the container too. The native
        // original-path fallback reads model attributes before its allow callback,
        // which fails for virtual/nested fields. Share our persisted-data resolver.
        // Until Capell is installed, an upload field of the application's is the native one.
        $this->app->bindIf(FileUpload::class, static fn (Application $app, array $parameters): FileUpload => $app->make(ApplicationInstallation::class)->isInstalled()
            ? $app->make(AdminFileUpload::class, $parameters)
            : new FileUpload(...$parameters));
        $this->app->bind(RoleTemplatePermissions::class, AdminRoleTemplatePermissions::class);
        $this->app->scoped(EmbeddedExtensionPermissions::class);
        $this->app->bindIf(SpatieMediaLibraryFileUpload::class, static fn (Application $app, array $parameters): SpatieMediaLibraryFileUpload => $app->make(ApplicationInstallation::class)->isInstalled()
            ? $app->make(AdminSpatieMediaLibraryFileUpload::class, $parameters)
            : new SpatieMediaLibraryFileUpload(...$parameters));

        // A signed-in person who hits a screen their role lacks, or a deleted record, stays inside the admin.
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->renderable(new RenderAdminProblemPage);
            }
        });

        // Every impersonation button asks Capell's rule and the application's, and so does the switch of session
        // behind it. A manager of the application's own is left in place, and nothing asks before the install.
        $this->app->bind(Impersonate::class, static fn (Application $app, array $parameters): Impersonate => InstallMode::isEmbedded() || ! $app->make(ApplicationInstallation::class)->isInstalled()
            ? new Impersonate(...$parameters)
            : new ImpersonateAction(...$parameters));
        $this->app->extend(ImpersonateManager::class, static fn (ImpersonateManager $manager): ImpersonateManager => $manager::class === ImpersonateManager::class
            ? new GuardedImpersonateManager
            : $manager);

        $this->registerAdminEventSystem();
        $this->registerShortCircuitingPersistentMiddleware();
        $this->registerLivewireSiteScope();

        $this->app->scoped(PaletteRequestState::class);
        $this->app->scoped(MediaUseFinder::class);
        $this->app->scoped(PageAddressReasons::class);
        $this->app->scoped(LivewireSiteScope::class);
        $this->app->scoped(ListAdminTranslationLocalesAction::class);
        $this->app->scoped(ImpersonationCeiling::class);
        $this->app->scoped(AdminUploadGrantRepository::class);
        $this->app->scoped(AdminUploadDeletion::class);
        $this->app->scoped(FilesOfOneSave::class);

        $events = $this->app->make(Dispatcher::class);
        $events->listen(TransactionBeginning::class, [AdminUploadGrantTransactionListener::class, 'beginning']);
        $events->listen(TransactionCommitted::class, [AdminUploadGrantTransactionListener::class, 'committed']);
        $events->listen(TransactionRolledBack::class, [AdminUploadGrantTransactionListener::class, 'rolledBack']);

        $this->app->singleton(Bin::class);
        Bin::keeps(Page::class);
        $this->app->singleton(AgentAdminAuthorization::class);
        $this->app->singleton(AgentAdminConfirmationStore::class);
        $this->app->singleton(AgentAdminPropertyValuePresenter::class);
        $this->app->singleton(AgentAdminToolRegistry::class);
        $this->app->singleton(AgentAdminToolInvocationService::class);

        $this->app->singleton(StaticSiteGenerationDispatcher::class, UnavailableStaticSiteGenerationDispatcher::class);

        $this->app->bind(AdminMediaFieldFactory::class, LegacyAwareAdminMediaFieldFactory::class);
        // Keep the legacy class names as strings so existing package bindings
        // remain available without creating new deprecated symbol references.
        $this->app->bind(
            'Capell\\Core\\Contracts\\Media\\MediaFieldFactory',
            'Capell\\Admin\\Support\\Media\\LegacyAdminMediaFieldFactoryAdapter',
        );
        $this->app->bind(AdminPanelUrlResolver::class, FilamentAdminPanelUrlResolver::class);
        $this->app->tag([AdminUserAccessCheck::class, AdminRouteOwnershipCheck::class, AdminPanelUserRoleCheck::class, HostAccountPolicyCheck::class, EarlierUserNameCheck::class, StoredPeopleCheck::class, PeopleCanWorkCheck::class], DoctorCheck::TAG);
        $this->app->singleton(InstalledPanelRuntime::class);
        $this->app->singleton(LatePanels::class, static fn (Application $app): LatePanels => new LatePanels($app));
        $this->app->booting(static fn () => resolve(LatePanels::class)->arrange());
        // Asked for as soon as the application has started, before a request sets anybody's language.
        $this->app->singleton(SiteOwnLocale::class, static fn (): SiteOwnLocale => new SiteOwnLocale((string) config('app.locale', 'en')));
        $this->app->booted(static fn (Application $app): SiteOwnLocale => $app->make(SiteOwnLocale::class));
        $this->securePeekPreviews();
        // Each route records who serves it as it is registered, before any route is cached.
        ProvenanceRouteCollection::install($this->app->make(Router::class));

        // Stored public HTML carries Livewire snapshots without their rendering route, which updates reject.
        $this->app->tag([RequireRecordedRouteCacheStep::class, InvalidateCachedLivewireSnapshotsStep::class, GiveSiteToRolesStoredWithoutOneStep::class, RepairCopiedPageTextStep::class], 'capell.upgrade-steps');
        $this->app->tag([RefreshAdminPanelUpgradeTask::class], 'capell.upgrade-tasks');
        // Each export and import remembers the panel it was started in, which later serves its download.
        $events->listen('eloquent.created: *', static function (string $event, array $payload): void {
            if (($payload[0] ?? null) instanceof Model && TransferDownloadEnum::forModel($payload[0]) instanceof TransferDownloadEnum) {
                resolve(TransferOrigins::class)->record($payload[0]);
            }
        });
        $events->listen('eloquent.deleted: *', static function (string $event, array $payload): void {
            if (($payload[0] ?? null) instanceof Model && TransferDownloadEnum::forModel($payload[0]) instanceof TransferDownloadEnum) {
                resolve(TransferOrigins::class)->forget($payload[0]);
            }
        });
        // Translated forms drop their language tabs while the install has one language, so a new or removed language shows at once.
        $forgetLanguageTotal = static function (): void {
            resolve(AfterSave::class)->once('admin.language-total', static fn () => Cache::forget(CacheEnum::LanguageTotal->value));
        };
        $events->listen('eloquent.created: ' . Language::class, $forgetLanguageTotal);
        $events->listen('eloquent.deleted: ' . Language::class, $forgetLanguageTotal);
        $this->app->make(Dispatcher::class)->listen(RouteMatched::class, static function (RouteMatched $event): void {
            // Each route is served as its recorded ownership says, before its middleware runs.
            resolve(InstalledPanelRuntime::class)->reconcileMatchedRoute($event->route);
        });
        Livewire::addPersistentMiddleware([EnsureInstalledPanelAvailable::class]);
        $this->app->make(Dispatcher::class)->listen(InstalledRuntimeRefreshed::class, static function (InstalledRuntimeRefreshed $event): void {
            // Panels that are still to be made will hold what this package adds.
            if (resolve(LatePanels::class)->isWaiting()) {
                return;
            }

            foreach (Filament::getPanels() as $panel) {
                if ($panel->hasPlugin(CapellAdminPlugin::ID)) {
                    try {
                        resolve(CapellAdminPlugin::class)->synchronizePanelAdminSurface($panel);
                    } catch (PanelTopologyRefreshRequiredException) {
                        // The package activated correctly; only this process's panel is withheld.
                        Log::warning(__('capell-admin::message.extension_panel_refresh_deferred', ['panel' => $panel->getId()]), [
                            'package' => $event->package->name,
                            'panel' => $panel->getId(),
                        ]);
                    } catch (Throwable $throwable) {
                        // A new failure belongs to this activation; an earlier denial is deferred.
                        resolve(InstalledRuntimeLifecycle::class)->recordFailure($throwable, $event->package->name, self::class, 'admin', 'panel-refresh');

                        throw $throwable;
                    }
                }
            }
        });
        $this->app->singleton(EnumPresentationRegistry::class);
        $this->app->tag([CoreEnumPresentationContributor::class], EnumPresentationContributor::TAG);
        $this->app->bind(
            'capell.admin.create-default-pages-action',
            fn (): callable => function (Site $site, ?Collection $languages = null, ?array $pages = null): void {
                CreateDefaultPagesAction::run(site: $site, languages: $languages, pages: $pages);
            },
        );
        $this->app->singletonIf(FlagIconRendererContract::class, FlagIconRenderer::class);
        $this->app->bind(Select::class, CapellSelect::class);
        $this->app->singletonIf(PageTableStatusResolver::class, DefaultPageTableStatusResolver::class);
        $this->app->bind(ActivitySettingsReader::class, AdminActivitySettingsReader::class);

        // These concrete services are owned by Admin; unlike substitutable contracts above,
        // their identity must remain the one shared by the manager, facade, and container.
        $this->app->singleton(ExtensionPageRegistry::class);
        $this->app->singleton(AdminNotificationGroupRegistry::class);
        $this->app->singleton(NotificationChannelRegistry::class);
        $this->app->singleton(WidgetDiscovery::class);
        $this->app->singleton(ActivityResourceLinkRegistry::class);
        $this->app->singleton(AdminZoneRegistry::class);
        $this->app->singleton(AdminSurfaceContributionRegistry::class);
        $this->app->scoped(SharedDeleteImpact::class);

        $orderingAudit = $this->app->make(ExtensionOrderingAudit::class);
        if (! $orderingAudit->hasSource(AdminZoneRegistry::class)) {
            $orderingAudit->register(AdminZoneRegistry::class, static function (): array {
                $diagnostics = [];
                $adminZoneRegistry = resolve(AdminZoneRegistry::class);

                foreach (AdminZone::cases() as $zone) {
                    array_push($diagnostics, ...$adminZoneRegistry->orderingDiagnostics($zone));
                }

                return $diagnostics;
            });
        }

        if (! $orderingAudit->hasSource(AdminSurfaceContributionRegistry::class)) {
            $orderingAudit->register(AdminSurfaceContributionRegistry::class, static function (): array {
                resolve(LatePanels::class)->build();
                $diagnostics = [];
                $adminSurfaceContributionRegistry = resolve(AdminSurfaceContributionRegistry::class);

                foreach (AdminSurfaceContributionType::cases() as $type) {
                    array_push($diagnostics, ...$adminSurfaceContributionRegistry->orderingDiagnostics($type));
                }

                return $diagnostics;
            });
        }

        $this->app->singleton(AdminSurfaceContributionCache::class);
        $this->app->singleton(ReportRegistry::class);
        $this->app->singleton(DashboardFilamentWidgetRegistry::class);
        $this->app->singleton(MarketingStudioActionRegistry::class);
        $this->app->singleton(UserMenuItemRegistry::class);
        $this->app->singleton(ResourcePageViewRegistry::class);
        $this->app->singleton(AdminWorkspaceRegistry::class);
        $this->app->singleton(AdminWorkspacePreferenceStore::class);
        $this->app->scoped(AdminWorkspaceNavigator::class);
        $this->app->scoped(PageUrlRewritePromptState::class);
        $this->app->scoped(UserMenuItemResolver::class);
        $this->app->scoped(PageOpeningPreference::class);
        $this->app->singleton(OverviewStatRegistry::class);
        $this->app->singleton(AdminBridgeRegistry::class);
        $this->app->singleton(AdminBridgeRegistrar::class);
        $this->app->singleton(CapellAdminManager::class);
        $this->app->singleton(AdminFrontendRouteReservationContributor::class);
        $this->app->tag(PageFormDraftPart::class, PageDraftPart::TAG);
        $this->app->tag(AdminFrontendRouteReservationContributor::class, FrontendRouteReservationContributor::TAG);
        $this->app->singleton(AdminResourceResolverContract::class, AdminResourceResolver::class);
        $this->app->singleton(AdminPermissionSynchronizerContract::class, AdminPermissionSynchronizer::class);
        $this->app->bind(AdminExtensionFiles::class, FilamentExtensionFiles::class);
        $this->app->singleton(AdminSchemaExtensionPipeline::class);
        $this->app->singleton(ImportEntryRegistry::class);

        $this->app->tag([HealthDashboardAlertContributor::class, UpdatesDashboardAlertContributor::class, ContentDashboardAlertContributor::class], DashboardAlertContributor::TAG);
        $this->app->tag([], DashboardKpiContributor::TAG);
        $this->app->tag([], DashboardContentCountContributor::TAG);
        $this->app->tag([], PageTableExtender::TAG);
        $this->app->tag([], PageEditExtender::TAG);
        $this->app->tag([], PageExportExtender::TAG);
        $this->app->tag([PropertyConstraintPageAuthoringValidator::class], PageAuthoringValidator::TAG);

        $this->app->tag([AdminDashboardSettingsContributor::class], DashboardSettingsContributor::TAG);
        $this->app->tag([ExtensionHealthSiteHealthWidget::class], SiteHealthWidget::TAG);
        $this->app->tag([RegisteredChecksSiteHealthReportExtender::class, HostLoadSiteHealthReportExtender::class, ServerSettingsSiteHealthReportExtender::class, PageTreeSiteHealthReportExtender::class, PagesOutOfReachSiteHealthReportExtender::class, PeopleSiteHealthReportExtender::class, SlowPagesSiteHealthReportExtender::class, NotificationsSiteHealthReportExtender::class, CopiedPageTextSiteHealthReportExtender::class], SiteHealthReportExtender::TAG);
        $this->app->tag([AdminScreenRequestSubject::class], NamesRequestSubject::TAG);

        $this->app->singletonIf(ContentHealthDataProvider::class, NullContentHealthDataProvider::class);
        $this->app->singletonIf(DashboardAnalyticsDataProvider::class, DefaultDashboardAnalyticsDataProvider::class);
        $this->app->singletonIf(DashboardApprovalsDataProvider::class, PageReviewApprovalsDataProvider::class);
        $this->app->singletonIf(DashboardWorkDataProvider::class, NullDashboardWorkDataProvider::class);
        $this->app->singletonIf(DashboardVisitorsProvider::class, NullDashboardVisitorsProvider::class);
        $this->app->singletonIf(DashboardPageRankingProvider::class, NullDashboardPageRankingProvider::class);
        $this->app->singletonIf(DashboardPageLanguageMatcher::class, NativeDashboardPageLanguageMatcher::class);
        $this->app->singletonIf(RecentlyPublishedDataProvider::class, NullRecentlyPublishedDataProvider::class);
        $this->app->singletonIf(MyWorkQueueDataProvider::class, NullMyWorkQueueDataProvider::class);
        $this->app->singletonIf(SiteStatsDataProvider::class, DefaultSiteStatsDataProvider::class);
        $this->app->singletonIf(ActivityTrailQueryProvider::class, NullActivityTrailQueryProvider::class);
        $this->app->scoped(AdminDashboardDataRequestCache::class);
        // Filament swaps Livewire's data store so partial rendering can share component state.
        // Keep that store stable for one request so Livewire validation state persists
        // without leaking component state into the next long-lived worker operation.
        $this->app->scoped(DataStore::class, static fn (): DataStoreOverride => new DataStoreOverride);
        $this->app->singletonIf(PageExporter::class, NullPageExporter::class);
        $this->app->singletonIf(RedirectUrlRecorder::class, PageUrlRedirectUrlRecorder::class);
        $this->app->singleton(RegistryInspectorInterface::class, RegistryInspector::class);
        $this->app->singleton(ExtensionManagementSurfaceRegistry::class);
        $this->app->scoped(ExtensionOperationsRequestCache::class);
        $this->app->singleton(ExtensionsPageActionRegistry::class);
        // Bound rather than resolved by class name so an installed Marketplace
        // can replace it. Admin never names the replacement; the bridge does.
        $this->app->bind(ExtensionRemovalCoordinator::class, InRequestExtensionRemovalCoordinator::class);
        $this->app->scoped(AdminNavigationBadgeCountCache::class);
        $this->app->scoped(NavigationGroupResolver::class);
        $this->app->scoped(AdminNavigationOrganiser::class);
        $this->app->scoped(RedirectHealthRequestCache::class);
        $this->app->scoped(ThemeLibraryRuntime::class);
        $this->app->scoped(MediaDuplicateIndex::class);
        $this->callAfterResolving(MakerRegistryInterface::class, function (MakerRegistryInterface $registry): void {
            $registry->register($this->app->make(AdminBladeComponentMaker::class));
            $registry->register($this->app->make(AdminConfiguratorMaker::class));
            $registry->register($this->app->make(FilamentWidgetMaker::class));
        });

        $this->callAfterResolving(ImportEntryRegistry::class, function (ImportEntryRegistry $registry): void {
            $registry->register(new ImportEntryData(
                key: 'redirects.csv',
                labelKey: 'capell-admin::exchanger.import.redirects',
                descriptionKey: 'capell-admin::exchanger.import.redirects_description',
                icon: 'heroicon-o-arrow-up-tray',
                sort: 30,
                pageClasses: [ManageRedirects::class],
                actionFactory: fn (): ImportAction => ImportAction::make('importRedirects')
                    ->label(__('capell-admin::exchanger.import.redirects'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->authorize(fn (): bool => Gate::allows('import', RedirectResource::getModel()))
                    ->importer(RedirectImporter::class),
                authorize: fn (): bool => Gate::allows('import', RedirectResource::getModel()),
            ));
        });

        $this->registerNotificationGroups();

        $this->app->tag([AdminContributionReceiptPreparer::class], PreparesExtensionContributionReceipts::TAG);

        $this->app->singleton(
            AdminRuntimeActivator::class,
            fn (): AdminRuntimeActivator => new AdminRuntimeActivator(
                $this->app->make(AdminBridgeRegistry::class),
                function (): void {
                    $receipts = $this->app->make(ExtensionContributionReceiptRegistry::class);
                    $contexts = $receipts->providerContexts(self::class);
                    // Direct provider registration may not retain manifest receipt contexts.
                    $contexts = $contexts !== [] ? $contexts : [
                        ExtensionContributionReceiptContext::foundation(self::$packageName, 'admin', self::class),
                    ];
                    $receipts->withContexts($contexts, function (): void {
                        $this->prepareAdminRuntime();
                    });
                },
                function (): void {
                    $this->activateAdminRuntime();
                },
                function (string $packageName): void {
                    CapellAdmin::bootAdminBridges($packageName);
                },
            ),
        );
    }

    #[Override]
    protected function bootPackageMigrations(): self
    {
        // Keep the same ledger/rollback identity as Capell's package publisher.
        // Spatie's default publisher replaces even an existing timestamp.
        foreach (CapellAdmin::getMigrations() as $migration) {
            $this->publishes([
                __DIR__ . '/../../database/migrations/' . $migration . '.php' => database_path('migrations/' . $migration . '.php'),
            ], 'capell-admin-migrations');
        }

        return $this;
    }

    #[Override]
    protected function bootPackage(): self
    {
        // Livewire rejects any single property update whose dot path is deeper than payload.max_nesting_depth (10
        // by default). Admin forms nest rich text under mountedActions.0.data, so the limit is raised for admin
        // component updates only; public frontend components keep the host's own limit. A host that sets a higher
        // limit keeps it, and a numeric string from env() counts.
        $hostDepth = self::hostNestingDepth(config('livewire.payload.max_nesting_depth'));
        config()->set('livewire.payload.max_nesting_depth', $hostDepth);
        config()->set('livewire.payload.max_components', self::maxComponents(config('livewire.payload.max_components')));

        // A host route answering on an admin panel's path keeps serving, but shares the panel's URLs, so it is
        // reported. Only uncached boots check: a cached application reports it through the doctor check.
        $this->app->booted(static function (Application $app): void {
            if ($app->routesAreCached()) {
                return;
            }

            resolve(LatePanels::class)->withPanels(static function (): void {
                foreach (resolve(InstalledPanelRuntime::class)->panelPathCollisions() as $collision) {
                    [$route, $panel] = explode(' -> ', $collision, 2) + [1 => ''];
                    Log::warning(__('capell-admin::message.route_panel_path_collision', ['route' => $route, 'panel' => $panel]));
                }
            });
        });
        // A Livewire update replays the persistent middleware of the route that rendered the
        // component; that route is reconciled first, as it stands now. Registered at boot, once
        // Livewire's event bus exists.
        before('snapshot-verified', static function (array $snapshot): void {
            $path = $snapshot['memo']['path'] ?? null;
            $method = $snapshot['memo']['method'] ?? null;
            if (! is_string($path) || ! is_string($method) || ! resolve(HandleRequests::class)->isLivewireRoute()) {
                return;
            }

            resolve(InstalledPanelRuntime::class)->reconcileLivewireReplay(request(), $path, $method, $snapshot['memo'][InstalledPanelRuntime::SNAPSHOT_MEMO] ?? null);
        });
        // Registered after the reconcile listener above: listeners run in order, and the panel serving an update
        // is only known once that route has been reconciled.
        before('snapshot-verified', static function (array $snapshot) use ($hostDepth): void {
            config()->set('livewire.payload.max_nesting_depth', self::nestingDepthFor($hostDepth, self::isAdminSnapshot($snapshot)));
        });
        // Each snapshot is signed with the route that rendered its component, so an update is only
        // replayed through that same route.
        on('dehydrate', static function (LivewireComponent $component, ComponentContext $context): void {
            $context->addMemo(InstalledPanelRuntime::SNAPSHOT_MEMO, resolve(InstalledPanelRuntime::class)->renderingRouteIdentity(request()));
        });
        on('flush-state', static function (): void {
            resolve(InstalledPanelRuntime::class)->forgetReplayedRoute();
        });
        // A widget that throws while rendering shows its own failed state instead of failing every widget in the request.
        // Only while Livewire still has the method the replacement overrides: a renamed getView()
        // costs widget containment rather than failing every request.
        if (new ReflectionClass(HandleComponents::class)->hasMethod('getView') && ! resolve(HandleComponents::class) instanceof ContainedHandleComponents) {
            app()->instance(HandleComponents::class, new ContainedHandleComponents(resolve(HandleSynths::class)));
        }

        on('call', static fn (mixed $component, mixed $method): ?Closure => ContainWidgetRenderFailure::calling($component, $method));
        on('call', static fn (mixed $component, mixed $method): ?Closure => SayWhyItFailed::calling($component, $method));
        // Text put into an open form is typed text, whether it lands in a text box or in anything above one.
        on('update', TypedText::arriving(...));
        on('flush-state', ContainWidgetRenderFailure::flush(...));
        on('flush-state', SayWhyItFailed::flush(...));
        Event::listen(TransactionBeginning::class, WaitBeforeChanging::transactionBegan(...));
        Event::listen(TransactionBeginning::class, SayWhyItFailed::transactionBegan(...));
        on('exception', static function (mixed $component, Throwable $throwable, callable $stopPropagation): void {
            StoppedSave::note($component, $throwable);
            ShowUnplacedMessages::handle($component, $throwable);

            if (! SayPagesAreBusy::handle($component, $throwable, $stopPropagation) && ! SayWhyItFailed::handle($component, $throwable, $stopPropagation)) {
                ContainWidgetRenderFailure::contain($component, $throwable, $stopPropagation);
            }
        });
        on('render', static function (mixed $component, mixed $view): void {
            ContainWidgetRenderFailure::apply($component, $view);
        });
        // A host's replacement page view, applied once the page's own mount() or hydrate() has run.
        after('mount', static function (mixed $component): void {
            ReplaceResourcePageView::apply($component);
        });
        after('hydrate', static function (mixed $component): void {
            ReplaceResourcePageView::apply($component);
        });
        // A lazy page runs its mount() as a call, after hydration; reapply once each call finishes.
        on('call', static fn (mixed $component): Closure => static function () use ($component): void {
            ReplaceResourcePageView::apply($component);
        });

        // Every delete, restore and delete for good says what was not done and why, in every list of every package.
        SelectionOutcome::register(ComponentManager::resolve());
        SayWhyItFailed::register(ComponentManager::resolve());

        // Every Capell table, including those of installed packages and those inside a host's
        // own panel, gets the one-sentence, one-button empty state. Registered here rather than
        // in the panel plugin so it holds wherever the table is built.
        // By name, because Table::configureUsing() loads the class in every command and on every public page.
        ComponentManager::resolve()->configureUsing(Table::class, static function (Table $table): void {
            if (CapellScreen::isCapellObject($table->getLivewire())) {
                OneActionEmptyState::configure($table);
            }
        });

        // Filament greys out Next during every request and drops a press on it. Leaving a field that saves on its own
        // starts such a request, so pressing Next straight after typing did nothing. The press now goes through:
        // Livewire sends it after the save, and Filament moves on one step however often somebody presses.
        // By name, as for the table above.
        ComponentManager::resolve()->configureUsing(Wizard::class, static function (Wizard $wizard): void {
            $wizard->extraAlpineAttributes(static fn (Wizard $component): array => CapellScreen::isCapellObject($component->getLivewire()) ? [
                'x-on:click.capture' => "\$event.target.closest('.fi-sc-wizard-footer > [aria-disabled]')?.removeAttribute('aria-disabled')",
            ] : [], merge: true);
        });

        ComponentManager::resolve()->configureUsing(
            BaseFileUpload::class,
            static function (BaseFileUpload $upload): void {
                // Until Capell is installed, every upload field is the application's own.
                if (! resolve(ApplicationInstallation::class)->isInstalled()) {
                    return;
                }

                if (! $upload instanceof SpatieMediaLibraryFileUpload) {
                    $upload->beforeStateDehydrated(static function (BaseFileUpload $component): void {
                        StoreAdminUploadedFilesAction::run($component);
                    }, shouldUpdateValidatedStateAfter: true);
                }

                if (! $upload instanceof AdminFileUpload && ! $upload instanceof AdminSpatieMediaLibraryFileUpload) {
                    // Keep native subclass methods intact. The native guard's
                    // condition runs before validation, previews and removal;
                    // authorise there before bypassing its top-level-only lookup.
                    $upload->preventFilePathTampering(static function (BaseFileUpload $component): bool {
                        ValidateAdminUploadStateAction::run($component);

                        return false;
                    });

                    return;
                }

                $upload->preventFilePathTampering();
            },
            isImportant: true,
        );

        $publishDirectory = realpath(__DIR__ . '/../../publishes');

        throw_if($publishDirectory === false, RuntimeException::class, 'Publish directory not found.');

        $this->app->make(FinishedStylesheetRegistry::class)->register(FilamentThemeViteConfig::THEME_PATH, $publishDirectory . '/styles/admin-theme.css');

        // A fresh host panel gains the plugin after its install-time asset copy.
        // Register request-loaded assets here so publication does not depend on
        // that panel having already been integrated in the current process.
        FilamentAsset::register([
            Js::make(
                'rich-content-plugins/highlight',
                $publishDirectory . '/build/js/filament/rich-content-plugins/highlight.js',
            )->loadedOnRequest(),
            Js::make(
                'rich-content-plugins/stored-html',
                $publishDirectory . '/build/js/filament/rich-content-plugins/stored-html.js',
            )->loadedOnRequest(),
            Js::make('text-images', $publishDirectory . '/build/js/filament/text-images.js')->loadedOnRequest(),
            Js::make('keep-newer-state', $publishDirectory . '/build/js/filament/keep-newer-state.js')->loadedOnRequest(),
            AlpineComponent::make('capell-agent-admin', $publishDirectory . '/build/js/agent/admin-bridge.js'),
            AlpineComponent::make('html-code-editor', $publishDirectory . '/build/js/components/html-code-editor.js'),
            AlpineComponent::make('capell-repeater-tabs', $publishDirectory . '/build/js/components/repeater-tabs.js'),
            AlpineComponent::make('capell-keyboard-shortcuts', $publishDirectory . '/build/js/components/keyboard-shortcuts.js'),
            AlpineComponent::make('capell-content-lock-heartbeat', $publishDirectory . '/build/js/components/content-lock-heartbeat.js'),
            AlpineComponent::make('capell-media-drop-upload', $publishDirectory . '/build/js/components/media-drop-upload.js'),
            AlpineComponent::make('text-box', $publishDirectory . '/build/js/components/text-box.js'),
            ...TinyMceFiles::assets(),
        ], package: 'capell-admin');

        $this->app->booted(TinyMceFiles::loadOnlyWithTheBox(...));

        FilamentAsset::register([
            Css::make(
                self::CSS_LAYER_ORDER_ASSET_ID,
                __DIR__ . '/../../resources/css/filament/admin/layer-order.css',
            )->loadedOnRequest(),
            Css::make(self::CSS_ADMIN_ASSET_ID, __DIR__ . '/../../resources/css/capell-admin.css')->loadedOnRequest(),
            Css::make(self::CSS_PANEL_ASSET_ID, __DIR__ . '/../../resources/css/capell-panel.css')->loadedOnRequest(),
        ], self::$packageName);

        return $this;
    }

    #[Override]
    protected function bootInstalledPackage(): self
    {
        return $this
            ->registerAboutInfo()
            ->registerWidgetComponents()
            ->registerBlazeOptimizedComponentViews()
            ->registerServingEvents()
            ->registerAdminLivewireComponents()
            ->registerPublishCommands()
            ->registerSubscribers()
            ->registerModelInterceptors()
            ->registerPageUrlRewritePrompt()
            ->registerNotificationBellReset()
            ->registerInvitationRevocation()
            ->registerSuperAdminProtection()
            ->registerInstallUserPanelAccess()
            ->registerActAsOwnerAuditing()
            ->registerEventSourcingBridges()
            ->registerPolicies()
            ->registerSettingsSchemas()
            ->registerUpgradeNotificationSchedule()
            ->registerContentRetentionSchedule()
            ->registerModelObservers();
    }

    #[Override]
    protected function packageSetupCommand(): string
    {
        return 'capell:admin-setup';
    }

    /** @return array<int, string> */
    #[Override]
    protected function packageSetupParameters(): array
    {
        return [
            'url',
            'user',
            'languages',
            'sites',
            'assets',
            'theme',
            'skip-panel-integration',
            'panel',
            'configurators',
            'no-colors',
            'no-widgets',
            'no-navigation',
            'skip-permission-sync',
            'force',
        ];
    }

    /**
     * Whether a Livewire snapshot belongs to an admin component: served by an admin panel route, or a
     * Filament or Capell admin class.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private static function isAdminSnapshot(array $snapshot): bool
    {
        if (resolve(InstalledPanelRuntime::class)->servingPanel(request()) !== null) {
            return true;
        }

        $name = $snapshot['memo']['name'] ?? null;
        if (! is_string($name)) {
            return false;
        }

        try {
            $class = resolve('livewire.factory')->resolveComponentClass($name);
        } catch (Throwable) {
            return false;
        }

        return str_starts_with($class, 'Filament\\') || str_starts_with($class, 'Capell\\Admin\\');
    }

    /** They come after the application's own providers, whose macro of the same name stays. */
    private static function addComponentMacros(): void
    {
        Action::mixin(new ActionMacros, replace: false);
        Column::mixin(new ColumnMacros, replace: false);
        Component::mixin(new ComponentMacro, replace: false);
        ColorPicker::mixin(new ColorPickerMacro, replace: false);
        Field::mixin(new FieldMacro, replace: false);
        Repeater::mixin(new RepeaterMacro, replace: false);
        Schema::mixin(new SchemaMacro, replace: false);
        Select::mixin(new SelectMacro, replace: false);
        Textarea::mixin(new HelperCountTextMacro, replace: false);
        TextInput::mixin(new TextInputMacro, replace: false);
        TextInput::mixin(new HelperCountTextMacro, replace: false);
    }

    /**
     * The package installer registers a newly installed package's providers in its already-booted process
     * (console, queue worker, or the installer's own step request). That process serves no Livewire
     * update, and the next request boots with the admin package registered in time. Under Octane the
     * worker keeps this booted application for later requests, whose Livewire updates would reach the
     * mechanism captured before the late registration, so it is refused there. Anything that may be a
     * Livewire update, or any doubt, keeps the late registration refused.
     */
    private function lateRegistrationIsInstallingPackages(): bool
    {
        if ($this->runningUnderOctane()) {
            return false;
        }

        if (! $this->app->resolved(PackageSurfaceRegistrar::class)
            || ! $this->app->make(PackageSurfaceRegistrar::class)->isInstallingPackages()) {
            return false;
        }

        return ! $this->mayBeServingLivewireUpdate();
    }

    /**
     * Octane's start commands give every worker process LARAVEL_OCTANE=1. The 'octane' binding is not used:
     * it exists wherever the package is installed, including the console and queue processes that install.
     */
    private function runningUnderOctane(): bool
    {
        return filter_var(getenv('LARAVEL_OCTANE'), FILTER_VALIDATE_BOOLEAN);
    }

    private function mayBeServingLivewireUpdate(): bool
    {
        if (! $this->app->bound('request')) {
            return true;
        }

        try {
            $request = $this->app->make('request');

            if (! $request instanceof Request) {
                return true;
            }

            if ($request->hasHeader('X-Livewire')) {
                return true;
            }

            $updatePath = trim((string) parse_url((string) Livewire::getUpdateUri(), PHP_URL_PATH), '/');

            return $updatePath === '' || $request->is($updatePath);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Livewire replays persistent middleware through a mechanism resolved from the container.
     * Extending the binding covers both provider orders: before Livewire registers, the
     * extender wraps its resolution; after, it swaps the registered instance before any
     * mechanism boots. Once the application has booted, Livewire's listeners already hold
     * the original, so a late registration fails instead of leaving updates unguarded.
     */
    private function registerShortCircuitingPersistentMiddleware(): void
    {
        $this->app->extend(
            PersistentMiddleware::class,
            static fn (PersistentMiddleware $mechanism): PersistentMiddleware => $mechanism instanceof ShortCircuitingPersistentMiddleware
                ? $mechanism
                : new ShortCircuitingPersistentMiddleware,
        );
    }

    /** Each component of an update works in its own screen's site, and nothing of it outlives the request. */
    private function registerLivewireSiteScope(): void
    {
        $this->app->booted(static function (): void {
            before('snapshot-verified', static function (array $snapshot): void {
                resolve(LivewireSiteScope::class)->enter($snapshot['memo']['path'] ?? null);
            });
        });

        $this->app->make(Dispatcher::class)->listen(
            RequestHandled::class,
            static fn (RequestHandled $event) => resolve(LivewireSiteScope::class)->release($event->request),
        );
    }

    /**
     * Filament Peek names a user's previews with one token derived from their identifier, which never expires
     * and opens every later preview of theirs to anyone holding it. Each preview gets its own grant instead,
     * and the preview URL is opened only for the user and panel it was granted to.
     */
    private function securePeekPreviews(): void
    {
        $this->app->bind(PeekPreviewTokens::class, ScopedPeekPreviewTokens::class);

        // After every provider has merged its configuration, before Peek loads its preview route.
        $this->app->booting(static function (): void {
            config()->set(
                'filament-peek.internalPreviewUrl.middleware',
                AuthorisePeekPreview::around(config('filament-peek.internalPreviewUrl.middleware', ['web'])),
            );
        });
    }

    private function prepareAdminRuntime(): self
    {
        return $this
            ->registerAdminZones()
            ->registerMacros()
            ->registerPages()
            ->registerCoreReports()
            ->registerResources()
            ->registerWidgets()
            ->registerDashboardFilamentWidgets()
            ->registerOverviewStats();
    }

    private function registerAdminZones(): self
    {
        resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
            zone: AdminZone::PageEditHeaderWidgets,
            key: 'capell-admin.pages.edit.agent-readiness',
            resolver: static fn (AdminZoneContextData $context): array => [AgentPageReadinessWidget::class],
            visibility: static fn (AdminZoneContextData $context): bool => AgentPageReadinessWidget::isEligibleRecord($context->record),
            owner: 'capell-app/admin',
            source: self::class,
        ));

        resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
            zone: AdminZone::PageListTableColumns,
            key: 'capell-admin.pages.list.table.columns',
            resolver: static fn (AdminZoneContextData $context): array => PagesTable::defaultTableColumns(),
            position: ExtensionPosition::first(),
            owner: 'capell-app/admin',
            source: self::class,
        ));

        resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
            zone: AdminZone::ExtensionsDashboardHeaderActions,
            key: 'capell-admin.extensions.dashboard.header-actions',
            resolver: static fn (AdminZoneContextData $context): array => $context->subject instanceof ExtensionsPage
                ? array_values(resolve(ExtensionsPageActionRegistry::class)->headerActions($context->subject))
                : [],
            position: ExtensionPosition::first(),
            owner: 'capell-app/admin',
            source: self::class,
        ));

        resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
            zone: AdminZone::ExtensionsDashboardHeaderWidgets,
            key: 'capell-admin.extensions.dashboard.header-widgets',
            resolver: static fn (AdminZoneContextData $context): array => $context->subject instanceof ExtensionsPage
                ? [ExtensionStatsOverviewFilamentWidget::class]
                : [],
            position: ExtensionPosition::first(),
            owner: 'capell-app/admin',
            source: self::class,
        ));

        resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
            zone: AdminZone::ExtensionsDashboardTableFilters,
            key: 'capell-admin.extensions.dashboard.table.filters',
            resolver: static fn (AdminZoneContextData $context): array => $context->subject instanceof ExtensionTableDataSource
                ? array_values(ExtensionsTable::defaultTableFilters($context->subject))
                : [],
            position: ExtensionPosition::first(),
            owner: 'capell-app/admin',
            source: self::class,
        ));

        resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
            zone: AdminZone::ExtensionsDashboardTableColumns,
            key: 'capell-admin.extensions.dashboard.table.columns',
            resolver: static fn (AdminZoneContextData $context): array => $context->subject instanceof ExtensionTableDataSource
                ? array_values(ExtensionsTable::defaultTableColumns())
                : [],
            position: ExtensionPosition::first(),
            owner: 'capell-app/admin',
            source: self::class,
        ));

        resolve(AdminZoneRegistry::class)->register(new AdminZoneContributionData(
            zone: AdminZone::ExtensionsDashboardTableRecordActions,
            key: 'capell-admin.extensions.dashboard.table.record-actions',
            resolver: static fn (AdminZoneContextData $context): array => $context->subject instanceof ExtensionTableDataSource
                ? array_values(ExtensionsTable::defaultTableActions())
                : [],
            position: ExtensionPosition::first(),
            owner: 'capell-app/admin',
            source: self::class,
        ));

        return $this;
    }

    private function activateAdminRuntime(): self
    {
        $this->registerAssets();
        resolve(AdminZoneRegistry::class)->freeze();

        return $this;
    }

    private function registerResources(): self
    {
        return $this->registerAdminSurfaceCases(
            ResourceEnum::cases(),
            static fn (ResourceEnum $resourceEnum): AdminSurfaceContributionData => AdminSurfaceContributionData::resource(
                class: $resourceEnum->value,
                group: $resourceEnum->name,
            ),
        );
    }

    private function registerNotificationGroups(): self
    {
        $this->callAfterResolving(AdminNotificationGroupRegistry::class, static function (AdminNotificationGroupRegistry $registry): void {
            $registry->register(
                key: AdminNotificationGroupEnum::PackageOperations,
                label: AdminNotificationGroupEnum::PackageOperations->label(),
                description: AdminNotificationGroupEnum::PackageOperations->description(),
                defaultRecipients: ResolveDefaultPackageOperationRecipientsAction::run(...),
                canReceive: static fn (Model $user): bool => resolve(ResolveDefaultPackageOperationRecipientsAction::class)->canReceive($user),
                channels: [NotificationChannelEnum::Capell, NotificationChannelEnum::Mail, NotificationChannelEnum::Slack],
                defaultChannels: [NotificationChannelEnum::Capell, NotificationChannelEnum::Mail],
                frequency: NotificationFrequencyEnum::AtOnce,
            );

            // Those emails name their person and are sent whatever anybody chose. The group is here to say so.
            $registry->register(
                key: AdminNotificationGroupEnum::AccountSecurity,
                label: AdminNotificationGroupEnum::AccountSecurity->label(),
                description: AdminNotificationGroupEnum::AccountSecurity->description(),
                defaultRecipients: static fn (): Collection => new Collection,
                channels: [NotificationChannelEnum::Mail],
                defaultChannels: [NotificationChannelEnum::Mail],
                frequency: NotificationFrequencyEnum::AtOnce,
                mustBeSent: true,
                namesThePerson: true,
            );

            // The check asks for Site health and for every site, because the message names pages of all of them. With the
            // permission named here as well, the settings would offer it for roles whose people never get it.
            $registry->register(
                key: AdminNotificationGroupEnum::SlowPages,
                label: AdminNotificationGroupEnum::SlowPages->label(),
                description: AdminNotificationGroupEnum::SlowPages->description(),
                defaultRecipients: ResolveSlowPageRecipientsAction::run(...),
                canReceive: static fn (Model $user): bool => resolve(ResolveSlowPageRecipientsAction::class)->canReceive($user),
                channels: [NotificationChannelEnum::Mail],
                defaultChannels: [NotificationChannelEnum::Mail],
                frequency: NotificationFrequencyEnum::Weekly,
            );
        });

        $this->callAfterResolving(NotificationChannelRegistry::class, static function (NotificationChannelRegistry $channels): void {
            $channels->register(
                key: NotificationChannelEnum::Capell,
                via: 'database',
                label: static fn (): string => (string) __('capell-admin::notification_preferences.channel_capell'),
                messageMethod: ['toDatabase', 'toArray'],
                reaches: NotificationBell::worksFor(...),
            );
            $channels->register(
                key: NotificationChannelEnum::Mail,
                via: 'mail',
                label: static fn (): string => (string) __('capell-admin::notification_preferences.channel_mail'),
                messageMethod: 'toMail',
            );
            $channels->register(
                key: NotificationChannelEnum::Slack,
                via: SlackChannel::class,
                label: static fn (): string => (string) __('capell-admin::notification_preferences.channel_slack'),
                messageMethod: 'toSlack',
                shared: true,
                isReady: SlackConnection::isReady(...),
            );
        });

        Event::listen([NotificationSent::class, NotificationFailed::class], [RecordNotificationChannelResult::class, 'handle']);

        $this->app->tag([AdminNotificationPreferencesUserResourceBridge::class], UserResourceBridge::TAG);

        return $this;
    }

    private function registerPages(): self
    {
        // It needs no permission, so the role editor does not offer one.
        config()->push('filament-shield.pages.exclude', SettingsListPage::class);
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(SettingsListPage::class));

        // Whoever may open Site health for every site may use it, so it has no permission of its own either.
        config()->push('filament-shield.pages.exclude', ReportProblemPage::class);
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(ReportProblemPage::class));

        // Everybody decides about their own messages, and only a super admin about those of a role.
        foreach ([MyNotificationsPage::class, NotificationSettingsPage::class] as $page) {
            config()->push('filament-shield.pages.exclude', $page);
            CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page($page));
        }

        return $this->registerAdminSurfaceCases(
            PageEnum::cases(),
            static fn (PageEnum $pageEnum): AdminSurfaceContributionData => AdminSurfaceContributionData::page($pageEnum->value),
        );
    }

    private function registerCoreReports(): self
    {
        foreach ($this->coreReports() as $report) {
            CapellAdmin::registerReport($report);
        }

        return $this;
    }

    /** @return list<ReportDefinitionData> */
    private function coreReports(): array
    {
        $reports = [
            AccessibilityReadinessReport::class => [
                'key' => 'core.accessibility_readiness',
                'label' => 'capell-admin::reports.accessibility_readiness_label',
                'description' => 'capell-admin::reports.accessibility_readiness_description',
                'category' => 'capell-admin::reports.category_content',
                'navigationSort' => 35,
                'capabilityTags' => ['accessibility', 'languages', 'media'],
                'home' => ReportHomeEnum::Pages,
            ],
            PublishingReadinessReport::class => [
                'key' => 'core.publishing_readiness',
                'label' => 'capell-admin::reports.publishing_readiness_label',
                'description' => 'capell-admin::reports.publishing_readiness_description',
                'category' => 'capell-admin::reports.category_workflow',
                'navigationSort' => 60,
                'capabilityTags' => ['publishing', 'workflow'],
                'home' => ReportHomeEnum::Pages,
            ],
            DemoInstallHealthReport::class => [
                'key' => 'core.demo_install_health',
                'label' => 'capell-admin::reports.demo_install_health_label',
                'description' => 'capell-admin::reports.demo_install_health_description',
                'category' => 'capell-admin::reports.category_operations',
                'navigationSort' => 100,
                'capabilityTags' => ['demo', 'install'],
            ],
            PackageReadinessReport::class => [
                'key' => 'core.package_readiness',
                'label' => 'capell-admin::reports.package_readiness_label',
                'description' => 'capell-admin::reports.package_readiness_description',
                'category' => 'capell-admin::reports.category_operations',
                'navigationSort' => 110,
                'capabilityTags' => ['packages', 'readiness'],
            ],
            PublicRenderSafetyReport::class => [
                'key' => 'core.public_render_safety',
                'label' => 'capell-admin::reports.public_render_safety_label',
                'description' => 'capell-admin::reports.public_render_safety_description',
                'category' => 'capell-admin::reports.category_security',
                'navigationSort' => 120,
                'capabilityTags' => ['frontend', 'security'],
            ],
        ];

        return array_map(
            fn (string $pageClass, array $definition): ReportDefinitionData => new ReportDefinitionData(
                // Written out above, because reading it from the page loads the page in every command.
                key: $definition['key'],
                label: $definition['label'],
                description: $definition['description'],
                package: static::$packageName,
                category: $definition['category'],
                pageClass: $pageClass,
                navigationSort: $definition['navigationSort'],
                capabilityTags: $definition['capabilityTags'],
                home: $definition['home'] ?? ReportHomeEnum::Health,
            ),
            array_keys($reports),
            array_values($reports),
        );
    }

    private function registerWidgets(): self
    {
        return $this->registerAdminSurfaceCases(
            FilamentWidgetEnum::cases(),
            static fn (FilamentWidgetEnum $widgetEnum): AdminSurfaceContributionData => AdminSurfaceContributionData::widget($widgetEnum->value),
        );
    }

    /**
     * @template TCase
     *
     * @param  list<TCase>  $cases
     * @param  callable(TCase): AdminSurfaceContributionData  $makeContribution
     */
    private function registerAdminSurfaceCases(array $cases, callable $makeContribution): self
    {
        foreach ($cases as $case) {
            CapellAdmin::contributeToAdminSurface($makeContribution($case));
        }

        return $this;
    }

    private function registerAssets(): self
    {
        foreach (AdminAssetEnum::cases() as $assetEnum) {
            CapellAdmin::registerAsset(
                $assetEnum->getAsset(),
                new AdminAssetData(
                    formClass: $assetEnum->getFormClass(),
                    createAction: $assetEnum->getCreateActionClass(),
                    defaultDataAction: $assetEnum->getDefaultDataActionClass(),
                ),
            );
        }

        return $this;
    }

    private function registerPublishCommands(): self
    {
        $this->publishes([
            $this->package->basePath('/../publishes/config/') => config_path(),
        ], 'capell-admin-config');

        return $this;
    }

    private function registerAdminLivewireComponents(): self
    {
        return $this->registerLivewireComponentDefinitions([
            'capell-admin::header.admin-tools' => AdminTools::class,
            'capell-admin::header.admin-workspace-switcher' => AdminWorkspaceSwitcher::class,
            'capell-admin::header.navigation-tree' => NavigationTree::class,
            'capell-admin::info-banner' => InfoBanner::class,
            // Plain alias because the namespace resolves to Capell\Admin\Livewire.
            'capell-admin-page-scratch-draft-panel' => PageScratchDraftPanel::class,
            'capell-admin-publish-status-panel' => PublishStatusPanel::class,
            'capell-admin-suggested-redirects-table' => SuggestedRedirectsTable::class,
            // Registered once for every list that declares the kit, under the class name
            // Filament itself uses for resource widgets.
            ListKitStatsWidget::class => ListKitStatsWidget::class,
            ListKitChartWidget::class => ListKitChartWidget::class,
        ], [
            'namespace' => 'capell-admin',
            'classNamespace' => 'Capell\\Admin\\Livewire',
            'viewPath' => __DIR__ . '/../../resources/views/livewire',
            'classPath' => __DIR__ . '/../Livewire',
            'classViewPath' => __DIR__ . '/../../resources/views/livewire',
        ]);
    }

    private function registerServingEvents(): self
    {
        if (! $this->app->bound('filament')) {
            return $this;
        }

        Filament::serving(function (): void {
            Livewire::forceAssetInjection();

            event(new ServingAdmin);
        });

        return $this;
    }

    private function registerActAsOwnerAuditing(): self
    {
        Event::subscribe(ActAsOwnerEventSubscriber::class);

        return $this;
    }

    /**
     * Wire the event-sourcing admin bridges: route page activity-revert through
     * the event-sourcing rollback, and register the workflow publish-panel
     * extender. The engine and aggregates live in core; admin owns the UI seam.
     */
    private function registerEventSourcingBridges(): self
    {
        resolve(AdminBridgeRegistrar::class)->activityRevertHandler(EventSourcedActivityRevertHandler::class);

        $this->app->tag([WorkflowPublishPanelExtender::class], PublishPanelExtender::TAG);

        return $this;
    }

    private function registerDashboardFilamentWidgets(): self
    {
        $widgets = [
            DashboardEnum::Main->value => [
                DashboardAlertsFilamentWidget::class,
                DashboardKpisFilamentWidget::class,
                DashboardScheduledPublishingTable::class,
                DashboardRecentChangesTable::class,
                DashboardApprovalsTable::class,
                DashboardTopPagesTable::class,
                DashboardTrafficChart::class,
                SecurityAttentionFilamentWidget::class,
                HostLoadAttentionFilamentWidget::class,
                SiteStatsOverviewFilamentWidget::class,
                AnalyticsOverviewFilamentWidget::class,
                AnalyticsTrendFilamentWidget::class,
                AnalyticsInsightsFilamentWidget::class,
                AnalyticsRecentActivityFilamentWidget::class,
                CapellAccountFilamentWidget::class,
                CapellInfoFilamentWidget::class,
                FirstRunChecklistFilamentWidget::class,
                HowItWentFilamentWidget::class,
                NeedsAttentionFilamentWidget::class,
                ListPagesFilamentWidget::class,
                RecentActivityFilamentWidget::class,
            ],
            DashboardEnum::MarketingStudio->value => [
                MarketingStudioQuickActionsFilamentWidget::class,
                MarketingStudioWorkQueueFilamentWidget::class,
                MarketingStudioLaunchReadinessFilamentWidget::class,
                MarketingStudioTimelineFilamentWidget::class,
                MarketingStudioAdvancedFilamentWidget::class,
            ],
            DashboardEnum::Extensions->value => [
                ExtensionStatsOverviewFilamentWidget::class,
                ExtensionHealthFilamentWidget::class,
                ExtensionDiagnosticsFilamentWidget::class,
                ExtensionUpdateReadinessFilamentWidget::class,
                ExtensionDependencyGraphFilamentWidget::class,
                ExtensionRuntimeCompatibilityFilamentWidget::class,
                ExtensionActionsFilamentWidget::class,
                RecentlyChangedExtensionsFilamentWidget::class,
                InstalledExtensionsFilamentWidget::class,
            ],
        ];

        foreach ($widgets as $dashboard => $widgetClasses) {
            foreach ($widgetClasses as $widgetClass) {
                CapellAdmin::registerDashboardFilamentWidget($widgetClass, DashboardEnum::from($dashboard));
            }
        }

        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Overview, SiteStatsOverviewFilamentWidget::class, DashboardEnum::Main);
        // Each person's own work leads the standard dashboard too: their drafts, and what waits for their review.
        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Setup, PersonalDraftsWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Setup, ApprovalsWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Pulse, AnalyticsOverviewFilamentWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Trends, AnalyticsTrendFilamentWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Insights, AnalyticsInsightsFilamentWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Activity, AnalyticsRecentActivityFilamentWidget::class, DashboardEnum::Main);
        CapellAdmin::registerDashboardPanel(DashboardRegionEnum::Activity, RecentActivityFilamentWidget::class, DashboardEnum::Main);

        CapellAdmin::registerUserMenuItem(
            key: 'my-notifications',
            label: static fn (): string => (string) __('capell-admin::notification_preferences.title'),
            icon: Heroicon::OutlinedBell,
            url: static fn (): string => MyNotificationsPage::getUrl(),
            visible: static fn (): bool => MyNotificationsPage::canAccess(),
            sort: 10,
        );

        // Where a person finds the getting-started list again after hiding it.
        CapellAdmin::registerUserMenuItem(
            key: 'first-run-checklist',
            label: static fn (): string => (string) __('capell-admin::dashboard.first_run_help_menu_item'),
            icon: Heroicon::OutlinedQuestionMarkCircle,
            url: static fn (): string => CapellDashboard::getUrl([CapellDashboard::SHOW_FIRST_RUN_CHECKLIST_QUERY => '1']),
            visible: static fn (): bool => resolve(AdminInstallState::class)->installed()
                && FirstRunChecklistFilamentWidget::canBeRestored(),
            sort: 900,
            group: 'help',
        );

        CapellAdmin::registerUserMenuItem(
            key: 'get-help',
            label: static fn (): string => (string) __('capell-admin::dashboard.get_help_menu_item'),
            icon: Heroicon::OutlinedChatBubbleLeftRight,
            url: 'https://github.com/capell-app/capell/discussions',
            sort: 910,
            group: 'help',
        );

        CapellAdmin::registerUserMenuItem(
            key: 'report-problem',
            label: static fn (): string => (string) __('capell-admin::report_problem.menu_item'),
            icon: Heroicon::OutlinedExclamationTriangle,
            url: static fn (): string => ReportProblemPage::getUrl(),
            visible: static fn (): bool => ReportProblemPage::canAccess(),
            sort: 920,
            group: 'help',
        );

        return $this;
    }

    private function registerOverviewStats(): self
    {
        $this->registerAudienceOverviewStats();

        // Inventory counts never move once a site is set up, so they are no
        // longer shown by default. They keep their registry keys — extensions
        // assert on them — and each gained its own settings key so an operator
        // can switch individual counts back on without re-enabling all four.
        $stats = [
            'pages' => ['label' => 'stat_total_pages', 'sort' => 10, 'value' => fn (): int => SiteAccess::current()->query(Page::class)->count()],
            'sites' => ['label' => 'stat_sites', 'sort' => 20, 'value' => fn (): int => SiteAccess::current()->query(Site::class)->count()],
            'languages' => ['label' => 'stat_languages', 'sort' => 30, 'value' => fn (): int => Language::query()->count()],
            'page_types' => ['label' => 'stat_page_types', 'sort' => 40, 'value' => fn (): int => Blueprint::query()->pageType()->count()],
        ];

        foreach ($stats as $key => $stat) {
            CapellAdmin::registerOverviewStat(
                key: 'capell_overview.' . $key,
                label: fn (): string => __(sprintf('capell-admin::dashboard.%s', $stat['label'])),
                value: $stat['value'],
                group: fn (): string => __('capell-admin::dashboard.overview_group_core'),
                description: fn (): string => __(sprintf('capell-admin::dashboard.overview_stat_%s_description', $key)),
                sort: $stat['sort'],
                defaultEnabled: false,
                settingsKey: 'capell_overview_' . $key,
                settingsLabel: fn (): string => __(sprintf('capell-admin::dashboard.%s', $stat['label'])),
                settingsDescription: fn (): string => __(sprintf('capell-admin::dashboard.overview_stat_%s_description', $key)),
            );
        }

        return $this;
    }

    private function registerAudienceOverviewStats(): self
    {
        $stats = [
            'visitors' => [
                'label' => 'stat_visitors',
                'sort' => 1,
                'value' => fn (): string => $this->audienceStatValue(
                    static fn (DashboardAnalyticsSnapshotData $snapshot): string => number_format($snapshot->averageDailyVisitors() ?? 0, 1),
                ),
                'description' => fn (): string => $this->audienceStatValue(
                    fn (DashboardAnalyticsSnapshotData $snapshot): string => __('capell-admin::dashboard.overview_stat_visitor_days', [
                        'count' => number_format($snapshot->visitorDays),
                        'change' => $this->changeDescription($snapshot->dailyVisitorsChangePercent()),
                    ]),
                ),
                'settingsDescription' => 'overview_stat_visitors_description',
            ],
            'views_per_visitor' => [
                'label' => 'stat_views_per_visitor',
                'sort' => 2,
                'value' => fn (): string => $this->audienceStatValue(
                    static fn (DashboardAnalyticsSnapshotData $snapshot): string => $snapshot->viewsPerDailyVisitor() === null
                        ? __('capell-admin::dashboard.overview_stat_no_data')
                        : number_format($snapshot->viewsPerDailyVisitor(), 1),
                ),
                'description' => fn (): string => $this->audienceStatValue(
                    static fn (DashboardAnalyticsSnapshotData $snapshot): string => __('capell-admin::dashboard.overview_stat_views_per_visitor_description'),
                ),
            ],
        ];

        foreach ($stats as $key => $stat) {
            CapellAdmin::registerOverviewStat(
                key: 'capell_overview.' . $key,
                label: fn (): string => __(sprintf('capell-admin::dashboard.%s', $stat['label'])),
                value: $stat['value'],
                group: fn (): string => __('capell-admin::dashboard.overview_group_audience'),
                description: $stat['description'],
                sort: $stat['sort'],
                defaultEnabled: true,
                settingsKey: 'capell_overview_' . $key,
                settingsLabel: fn (): string => __(sprintf('capell-admin::dashboard.%s', $stat['label'])),
                settingsDescription: fn (): string => __(sprintf(
                    'capell-admin::dashboard.%s',
                    $stat['settingsDescription'] ?? 'overview_group_audience_description',
                )),
                section: DashboardWidgetSectionEnum::Marketing,
            );
        }

        return $this;
    }

    /**
     * @param  Closure(DashboardAnalyticsSnapshotData): string  $resolve
     */
    private function audienceStatValue(Closure $resolve): string
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable) {
            return __('capell-admin::dashboard.overview_stat_no_data');
        }

        $snapshot = resolve(AdminDashboardDataRequestCache::class)->analyticsSnapshot($actor, 'this_week');

        if (! $snapshot->isAvailable()) {
            return __('capell-admin::dashboard.overview_stat_unavailable');
        }

        if (! $snapshot->collecting) {
            return __('capell-admin::dashboard.overview_stat_collection_disabled');
        }

        return $snapshot->hasVisitorSeries()
            ? $resolve($snapshot)
            : __('capell-admin::dashboard.overview_stat_no_data');
    }

    private function changeDescription(?float $change): string
    {
        if ($change === null) {
            return __('capell-admin::dashboard.overview_stat_no_comparison');
        }

        return __('capell-admin::dashboard.overview_stat_change', [
            'change' => ($change > 0 ? '+' : '') . number_format($change, 1),
        ]);
    }

    private function registerPolicies(): self
    {
        // Policies live in Capell\Admin\Policies but the models they gate
        // live in Capell\Core\Models. Laravel's convention-based resolver
        // looks for App\Policies\* from Capell\Core\Models\* and won't find
        // them. Register explicitly so that Gate::inspect/allows/denies
        // invoked outside Filament's resource-scoped policy lookup (e.g.
        // from Actions, CLI, queued jobs) still resolves the right policy.
        $policies = [
            Activity::class => ActivityPolicy::class,
            BlockTemplate::class => BlockTemplatePolicy::class,
            Page::class => PagePolicy::class,
            PageUrl::class => RedirectPolicy::class,
            Layout::class => LayoutPolicy::class,
            Media::class => MediaPolicy::class,
            Site::class => SitePolicy::class,
            Blueprint::class => BlueprintPolicy::class,
            Language::class => LanguagePolicy::class,
            InboundWebhookEvent::class => InboundWebhookEventPolicy::class,
            Theme::class => ThemePolicy::class,
            SiteDomain::class => SiteDomainPolicy::class,
        ];

        // Inside a host's panel, who may manage the host's people and roles is for the host to say.
        if (InstallMode::isEmbedded()) {
            $this->app->booted(static fn () => HostAccountPolicies::register());
        } else {
            $policies = [...$policies, ...HostAccountPolicies::models()];
        }

        foreach ($policies as $model => $policy) {
            // Auto-discovery is not an explicit host choice. Preserve explicit
            // registrations for this model and its ancestors.
            $hasExplicitPolicy = array_any(
                array_keys(Gate::policies()),
                static fn (string $registeredModel): bool => is_a($model, $registeredModel, true),
            );

            if (class_exists($model)) {
                $reflection = new ReflectionClass($model);
                do {
                    $hasExplicitPolicy = $hasExplicitPolicy || $reflection->getAttributes(UsePolicy::class) !== [];
                } while ($reflection = $reflection->getParentClass());
            }

            if (! $hasExplicitPolicy) {
                Gate::policy($model, $policy);
            }
        }

        return $this;
    }

    private function registerAdminEventSystem(): self
    {
        $this->app->singletonIf(AdminEventRegistry::class);

        $this->app->singletonIf(AdminEventRouter::class);

        return $this;
    }

    private function registerPageUrlRewritePrompt(): self
    {
        Event::listen(MediaHasBeenAddedEvent::class, static fn (MediaHasBeenAddedEvent $event) => resolve(FilesOfOneSave::class)->storedMedia($event->media));
        Event::listen(PageUrlsRewritten::class, [RememberPageUrlRewriteForPrompt::class, 'handle']);
        Event::listen(PageDraftScheduleStopped::class, static fn (PageDraftScheduleStopped $event) => TellPageDraftScheduleStoppedAction::run(
            $event->record,
            $event->scheduledBy,
            (string) __('capell-admin::page_saving.schedule_stopped_edited', ['name' => data_get($event->changedBy, 'name') ?: __('capell-admin::page_saving.someone')]),
        ));

        return $this;
    }

    private function registerNotificationBellReset(): self
    {
        Event::listen([DatabaseSchemaChanged::class, MigrationsEnded::class], static fn () => NotificationBell::forget());

        return $this;
    }

    private function registerInstallUserPanelAccess(): self
    {
        Event::listen(InstallUserCreated::class, [GrantPanelAccessToInstallUser::class, 'handle']);
        Event::listen(Login::class, [OpenHomepageEditorOnSignIn::class, 'handle']);

        return $this;
    }

    private function registerInvitationRevocation(): self
    {
        Event::listen(Login::class, [RevokePendingInvitation::class, 'handleLogin']);
        Event::listen(PasswordReset::class, [RevokePendingInvitation::class, 'handlePasswordReset']);
        Event::listen(NotificationSending::class, [KeepAccountLinksOnKnownAddresses::class, 'handle']);

        // Scoped to the user model's updates; an insert never revokes.
        $userModel = config('auth.providers.users.model');

        if (is_string($userModel) && $userModel !== '') {
            Event::listen('eloquent.updated: ' . $userModel, [RevokePendingInvitation::class, 'handleUpdated']);
            Event::listen('eloquent.updated: ' . $userModel, [SendPasswordChangedNotification::class, 'handle']);
        }

        return $this;
    }

    private function registerSuperAdminProtection(): self
    {
        $userModel = config('auth.providers.users.model');

        if (is_string($userModel) && $userModel !== '') {
            Event::listen('eloquent.deleting: ' . $userModel, SuperAdminProtection::guardDeleting(...));
        }

        $roleModel = resolve(PermissionRegistrar::class)->getRoleClass();
        Event::listen('eloquent.updating: ' . $roleModel, SuperAdminProtection::guardRoleUpdating(...));
        Event::listen('eloquent.deleting: ' . $roleModel, RolePermissionCeiling::guardRoleDeleting(...));

        Event::listen(QueryExecuted::class, AccountQuestionMemo::forgetAfterWrite(...));
        // A page request can also run queued jobs, and another process may change a role between two of them.
        Event::listen([TransactionCommitted::class, TransactionRolledBack::class, JobProcessing::class], AccountQuestionMemo::forget(...));

        return $this;
    }

    private function registerSubscribers(): self
    {
        CapellCore::subscriberManager()->subscribe(AdminConfiguratorsSubscriber::class);

        return $this;
    }

    private function registerWidgetComponents(): self
    {
        CapellAdmin::registerDiscoverableWidgets(app_path('Filament/Widgets'), 'App\\Filament\\Widgets');
        CapellAdmin::registerWidget(CardsFilamentWidget::class);
        CapellAdmin::registerWidget(ContentFilamentWidget::class);

        return $this;
    }

    private function registerBlazeOptimizedComponentViews(): self
    {
        return $this->registerBlazeOptimizedViews([
            __DIR__ . '/../../resources/views/components/alert.blade.php',
        ]);
    }

    private function registerMacros(): self
    {
        Testable::mixin(new TestableMacro);
        // A query needs no form or table, so this one cannot wait for them.
        Builder::mixin(new BuilderMacros);

        // Hanging these on their classes loads the classes, and most commands and public pages never make a form or table.
        // The container makes every one of them, so the first is early enough.
        $registered = false;
        $this->app->resolving(SupportComponent::class, static function () use (&$registered): void {
            if ($registered) {
                return;
            }

            $registered = true;
            self::addComponentMacros();
        });

        return $this;
    }

    private function registerModelInterceptors(): self
    {
        /** @var class-string<Blueprint> $blueprintModel */
        $blueprintModel = Blueprint::class;

        $interceptors = [
            PageTypeEnum::Default->value => DefaultPageBlueprintInterceptor::class,
            PageTypeEnum::NotFound->value => NotFoundPageBlueprintInterceptor::class,
            PageTypeEnum::Home->value => HomePageBlueprintInterceptor::class,
            PageTypeEnum::Maintenance->value => MaintenancePageBlueprintInterceptor::class,
            PageTypeEnum::System->value => SystemPageBlueprintInterceptor::class,
        ];

        foreach ($interceptors as $pageType => $interceptorClass) {
            CapellCore::registerModelInterceptor(
                $blueprintModel,
                interceptorClass: $interceptorClass,
                key: [
                    'key' => $pageType,
                    'type' => BlueprintSubjectEnum::Page->getKey(),
                ],
            );
        }

        return $this;
    }

    private function registerSettingsSchemas(): self
    {
        $surface = $this->surface();
        $settingsGroups = [
            'core' => [
                'class' => CoreSettings::class,
                'label' => 'capell-admin::generic.core',
                'icon' => Heroicon::OutlinedCog6Tooth,
                'sort' => 90,
                'package' => CapellServiceProvider::$packageName,
                'schemas' => [CoreSettingsSchema::class],
            ],
            'admin' => [
                'class' => AdminSettings::class,
                'label' => 'capell-admin::generic.admin_settings',
                'icon' => Heroicon::OutlinedWrenchScrewdriver,
                'sort' => 91,
                'package' => static::$packageName,
                'schemas' => [AdminSettingsSchema::class, DashboardSettingsSchema::class],
            ],
            'theme_studio' => [
                'class' => ThemeStudioSettings::class,
                'label' => 'capell-admin::generic.theme_studio',
                'icon' => Heroicon::OutlinedSwatch,
                'sort' => 92,
                'package' => CapellServiceProvider::$packageName,
                'schemas' => [ThemeStudioSettingsSchema::class],
            ],
        ];

        foreach ($settingsGroups as $group => $settings) {
            $surface->settingsClass($group, $settings['class']);
            $surface->settingsMetadata(new SettingsGroupMetadata(
                group: $group,
                label: $settings['label'],
                icon: $settings['icon'],
                navigationGroup: 'settings',
                navigationSort: $settings['sort'],
                packageName: $settings['package'],
            ));

            foreach ($settings['schemas'] as $schema) {
                $surface->settingsSchema($group, $schema);
            }
        }

        return $this;
    }

    private function registerUpgradeNotificationSchedule(): self
    {
        if (! $this->configBoolean('capell-admin.upgrades.notifications.enabled', true)) {
            return $this;
        }

        $frequency = config('capell-admin.upgrades.notifications.frequency', 'weekly');

        $this->registerSchedule(function (Schedule $schedule) use ($frequency): void {
            $event = $schedule
                ->command('capell:admin-upgrade-summary-email')
                ->withoutOverlapping()
                ->onOneServer();

            match ($frequency) {
                'monthly' => $event->monthly(),
                default => $event->weekly(),
            };
        });

        return $this;
    }

    /**
     * Schedule the nightly retention sweeps for soft-deleted media and stale
     * page content snapshots — both operate on core-owned tables, so the admin
     * package owns their cadence rather than each consuming app.
     */
    private function registerContentRetentionSchedule(): self
    {
        $this->registerSchedule(function (Schedule $schedule): void {
            RunScheduledCommandInProcess::schedule($schedule, 'capell:publish-due-page-drafts')
                ->everyMinute()
                ->withoutOverlapping(5)
                ->onOneServer();

            $schedule->command('capell:admin-prune-upload-grants')
                ->hourly()
                ->withoutOverlapping()
                ->onOneServer();

            $schedule->command('capell:refresh-report-findings')
                ->hourly()
                ->withoutOverlapping()
                ->onOneServer();

            // A closure, not a command: nobody needs to run it by hand, and it starts no other PHP process.
            $schedule->call(static function (): void {
                SendSlowPagesEmailAction::run();
            })
                ->name('capell:slow-pages-email')
                ->weeklyOn(1, '08:00')
                ->onOneServer();

            $schedule->command('capell:clear-bin')
                ->dailyAt('03:15')
                ->withoutOverlapping()
                ->onOneServer();

            $schedule->command('capell:purge-soft-deleted-media')
                ->dailyAt('03:00')
                ->withoutOverlapping()
                ->onOneServer();
        });

        return $this;
    }

    private function configBoolean(string $key, bool $default): bool
    {
        $value = config($key, $default);

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    private function registerModelObservers(): self
    {
        Page::observe(AdminPageObserver::class);
        Layout::observe(AdminLayoutObserver::class);

        return $this;
    }
}
