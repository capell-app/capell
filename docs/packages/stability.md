# Extension stability

The extension surface catalogue has 223 entries: 45 stable, 176 experimental and 2 internal. Generated from the [extension surface catalogue](extension-surface-catalog.md) by `scripts/build-extension-surface-catalog.php`; do not edit it by hand.

Build on a stable surface and it follows the deprecation promise in [Extension API versioning](extension-api-versioning.md). An experimental surface can change in a minor release, so depend on it only when you accept that. An internal surface is not an extension API.

## Stable surfaces

| Job                       | Surface                                              | Kind           | Owner                 | What it is for                                                                                        |
| ------------------------- | ---------------------------------------------------- | -------------- | --------------------- | ----------------------------------------------------------------------------------------------------- |
| Project builds            | `InstallProjectBuildManifestAction`                  | action         | `capell-app/core`     | Target-compatible ordered package installation followed by deterministic SiteSpec application.        |
| Project builds            | `CanonicalizeProjectBuildManifestSigningInputAction` | action         | `capell-app/core`     | Canonical detached-signature input for portable project manifests.                                    |
| Project builds            | `ValidateProjectBuildManifestBundleAction`           | action         | `capell-app/core`     | Fail-closed signature and artifact validation for portable project manifests.                         |
| Project builds            | `VerifyProjectBuildManifestSignatureAction`          | action         | `capell-app/core`     | Ed25519 verification for portable project manifests.                                                  |
| Project builds            | `VerifyProjectBuildTargetCompatibilityAction`        | action         | `capell-app/core`     | Fail-closed Capell, PHP, and platform compatibility verification for project build targets.           |
| Project builds            | `ProjectBuildArtifactHandler`                        | contract       | `capell-app/core`     | Package-owned project artifact verification boundary.                                                 |
| Project builds            | `ProjectBuildPackageInstaller`                       | contract       | `capell-app/core`     | Consumer-owned exact package acquisition and installed-release evidence boundary.                     |
| Project builds            | `ProjectBuildArtifactReferenceData`                  | dto            | `capell-app/core`     | Typed portable project build artifact reference.                                                      |
| Project builds            | `ProjectBuildCompatibilityData`                      | dto            | `capell-app/core`     | Typed portable project build compatibility requirements.                                              |
| Project builds            | `ProjectBuildInstalledPackageData`                   | dto            | `capell-app/core`     | Verified installed package release evidence for project build consumers.                              |
| Project builds            | `ProjectBuildManifestData`                           | dto            | `capell-app/core`     | Typed portable project build manifest envelope.                                                       |
| Project builds            | `ProjectBuildPackageData`                            | dto            | `capell-app/core`     | Typed portable project build package reference.                                                       |
| Project builds            | `ProjectBuildRouteData`                              | dto            | `capell-app/core`     | Typed portable project build route.                                                                   |
| Project builds            | `ProjectBuildSignatureData`                          | dto            | `capell-app/core`     | Typed portable project build signature.                                                               |
| Project builds            | `ProjectBuildSiteData`                               | dto            | `capell-app/core`     | Typed portable project build site.                                                                    |
| Project builds            | `ProjectBuildSiteSpecReferenceData`                  | dto            | `capell-app/core`     | Typed portable project build SiteSpec reference.                                                      |
| Project builds            | `ProjectBuildArtifactHandlerRegistry`                | registry       | `capell-app/core`     | Runtime registry for portable project build artifact handlers.                                        |
| Project builds            | `capell.project-build.artifact-handler`              | tagged-service | `capell-app/core`     | Container tag for project build artifact handlers.                                                    |
| Cache invalidation        | `CacheInvalidationRule`                              | dto            | `capell-app/frontend` | Typed cache invalidation rule a package registers.                                                    |
| Cache invalidation        | `CacheInvalidationRegistry`                          | registry       | `capell-app/frontend` | Registers the cache invalidation rules a package declares.                                            |
| Cache invalidation        | `CacheInvalidationExecutor`                          | service        | `capell-app/frontend` | Runs registered cache invalidation rules for a changed model or event.                                |
| Render hooks              | `RenderHookRegistry`                                 | registry       | `capell-app/frontend` | Owner-aware ordered Frontend render hooks.                                                            |
| Settings                  | `RegistersExtensionSetting`                          | contract       | `capell-app/core`     | Manifest settings contribution boundary.                                                              |
| Settings                  | `SettingsSchemaRegistry`                             | registry       | `capell-app/core`     | Registers package settings classes for the admin settings screens.                                    |
| Content widgets           | `RegistersExtensionContentWidget`                    | contract       | `capell-app/core`     | Manifest content widget contribution boundary.                                                        |
| Site specs                | `SiteSpecApplier`                                    | contract       | `capell-app/core`     | Package-owned SiteSpec application boundary.                                                          |
| Site specs                | `capell.site-spec.applier`                           | tagged-service | `capell-app/core`     | Container tag for SiteSpec appliers.                                                                  |
| Admin screens             | `AdminZoneContribution`                              | contract       | `capell-app/admin`    | Typed stable Admin zone contribution boundary.                                                        |
| Admin screens             | `AdminZoneContextData`                               | dto            | `capell-app/admin`    | Explicit Admin zone render context.                                                                   |
| Admin screens             | `AdminZoneContributionData`                          | dto            | `capell-app/admin`    | Owner-aware typed Admin zone contribution.                                                            |
| Admin screens             | `AdminZone`                                          | enum           | `capell-app/admin`    | Stable Admin zone vocabulary.                                                                         |
| Admin screens             | `AdminBridgeRegistrar`                               | registrar      | `capell-app/admin`    | Registers package contributions to stable Admin zones.                                                |
| Admin screens             | `AdminBridgeRegistrar`                               | registrar      | `capell-app/admin`    | Registers permission-filtered role workspace tools from an Admin bridge.                              |
| Admin screens             | `AdminZoneRegistry`                                  | registry       | `capell-app/admin`    | Deterministic, permission-aware Admin zone composition.                                               |
| Events                    | `PackageInstalled`                                   | event          | `capell-app/core`     | Package lifecycle completion event.                                                                   |
| Reporting                 | `FailureCategory`                                    | enum           | `capell-app/core`     | Stable operational failure category values.                                                           |
| Reporting                 | `Severity`                                           | enum           | `capell-app/core`     | Stable PSR log-level severity values.                                                                 |
| Package setup and testing | `ExtensionContribution`                              | contract       | `capell-app/core`     | Core contribution boundary.                                                                           |
| Package setup and testing | `RecordsExtensionContributionReceipt`                | contract       | `capell-app/core`     | Neutral runtime contribution receipt boundary.                                                        |
| Package setup and testing | `PackageLifecycleAction`                             | contract       | `capell-app/core`     | Install, setup and uninstall lifecycle Action boundary.                                               |
| Package setup and testing | `ExtensionContributionData`                          | dto            | `capell-app/core`     | Typed manifest contribution data.                                                                     |
| Package setup and testing | `ExtensionContributionReceiptData`                   | dto            | `capell-app/core`     | Typed runtime contribution receipt.                                                                   |
| Package setup and testing | `ExtensionContributionTraceabilityData`              | dto            | `capell-app/core`     | Typed manifest runtime traceability envelope.                                                         |
| Package setup and testing | `AbstractPackageServiceProvider`                     | provider       | `capell-app/core`     | Package provider base class and its bootPackage, bootInstalledRuntime and bootInstalledPackage hooks. |
| Package setup and testing | `ExtensionTestHarness`                               | testing        | `capell-app/core`     | Manifest assertions plus real provider-bucket and receipt conformance checks.                         |

## Experimental registries and contracts

Experimental surfaces of other kinds (action, config, dto, enum, event, middleware, schema, support, value-object) are listed in the full catalogue.

A registry marked as planned works with contracts that may still be experimental: wait until both are stable before relying on the pair.

| Surface                                             | Kind           | Owner                    | Expected to stabilise by |
| --------------------------------------------------- | -------------- | ------------------------ | ------------------------ |
| `AdminSurfaceContributionRegistry`                  | registry       | `capell-app/admin`       | No plan                  |
| `AdminToolItem`                                     | contract       | `capell-app/admin`       | No plan                  |
| `AnswersPathsBelow`                                 | contract       | `capell-app/core`        | No plan                  |
| `ApplicationAreaRegistry`                           | registry       | `capell-app/frontend`    | No plan                  |
| `ApplicationNavigationResolver`                     | contract       | `capell-app/frontend`    | No plan                  |
| `BlueprintSubjectRegistry`                          | registry       | `capell-app/core`        | No plan                  |
| `CacheDependencyRegistry`                           | registry       | `capell-app/core`        | Planned, no date         |
| `CapellCore`                                        | facade         | `capell-app/core`        | No plan                  |
| `CapellDatabase`                                    | facade         | `capell-app/core`        | No plan                  |
| `ChecksExtensionHealth`                             | contract       | `capell-app/core`        | No plan                  |
| `CollectsDailyMetrics`                              | contract       | `capell-app/core`        | No plan                  |
| `DashboardActivityContributor`                      | contract       | `capell-app/admin`       | No plan                  |
| `DashboardAlertContributor`                         | contract       | `capell-app/admin`       | No plan                  |
| `DashboardApprovalsDataProvider`                    | contract       | `capell-app/admin`       | No plan                  |
| `DashboardAttentionContributor`                     | contract       | `capell-app/admin`       | No plan                  |
| `DashboardAttentionRecoveryContributor`             | contract       | `capell-app/admin`       | No plan                  |
| `DashboardAudienceWidget`                           | contract       | `capell-app/admin`       | No plan                  |
| `DashboardContentCountContributor`                  | contract       | `capell-app/admin`       | No plan                  |
| `DashboardKpiContributor`                           | contract       | `capell-app/admin`       | No plan                  |
| `DashboardPageLanguageMatcher`                      | contract       | `capell-app/admin`       | No plan                  |
| `DashboardPageRankingProvider`                      | contract       | `capell-app/admin`       | No plan                  |
| `DashboardPublishingContributor`                    | contract       | `capell-app/admin`       | No plan                  |
| `DashboardPublishingHorizonContributor`             | contract       | `capell-app/admin`       | No plan                  |
| `DashboardVisitorsProvider`                         | contract       | `capell-app/admin`       | No plan                  |
| `DashboardWorkDataProvider`                         | contract       | `capell-app/admin`       | No plan                  |
| `DatabasePlatform`                                  | contract       | `capell-app/core`        | No plan                  |
| `DatabasePlatformRegistry`                          | registry       | `capell-app/core`        | No plan                  |
| `DatabaseProvisioner`                               | contract       | `capell-app/core`        | No plan                  |
| `DatabaseQueryDialect`                              | contract       | `capell-app/core`        | No plan                  |
| `DatabaseSchemaDialect`                             | contract       | `capell-app/core`        | No plan                  |
| `EvaluatesPageReadsForVisitor`                      | contract       | `capell-app/core`        | No plan                  |
| `EvaluatesPublicPageReadCandidatesIndividually`     | contract       | `capell-app/core`        | No plan                  |
| `ExtensionOrderResolver`                            | registry       | `capell-app/core`        | No plan                  |
| `FingerprintsPublicReadRules`                       | contract       | `capell-app/core`        | No plan                  |
| `FirstRunTaskContributor`                           | contract       | `capell-app/admin`       | No plan                  |
| `FrontendComponentContributor`                      | contract       | `capell-app/frontend`    | No plan                  |
| `FrontendPackageDependencyRegistry`                 | registry       | `capell-app/frontend`    | No plan                  |
| `FrontendRouteReservationContributor`               | contract       | `capell-app/core`        | No plan                  |
| `FrontendWidgetResourceUsageContributor`            | contract       | `capell-app/frontend`    | No plan                  |
| `HeaderMenuItem`                                    | contract       | `capell-app/admin`       | No plan                  |
| `HealthCheck`                                       | contract       | `capell-app/core`        | No plan                  |
| `HealthCheckRegistry`                               | registry       | `capell-app/core`        | Planned, no date         |
| `HidesPublicPageText`                               | contract       | `capell-app/core`        | No plan                  |
| `InteractionTargetCapabilityContributor`            | contract       | `capell-app/core`        | No plan                  |
| `KeepsRecordsOutOfLists`                            | contract       | `capell-app/core`        | No plan                  |
| `KnowsWhetherRecordsStayOutOfLists`                 | contract       | `capell-app/core`        | No plan                  |
| `MarketplaceComposerChangePublisher`                | contract       | `capell-app/marketplace` | No plan                  |
| `MarketplaceComposerRemovalAuthorizer`              | contract       | `capell-app/marketplace` | No plan                  |
| `MarketplaceComposerRequirementRemover`             | contract       | `capell-app/marketplace` | No plan                  |
| `MetricScopeAuthorizer`                             | contract       | `capell-app/core`        | No plan                  |
| `OutboundEventRegistry`                             | registry       | `capell-app/core`        | No plan                  |
| `PublicArtefactFence`                               | contract       | `capell-app/core`        | No plan                  |
| `PublicListingRegistry`                             | registry       | `capell-app/core`        | No plan                  |
| `PublicPageReadEligibility`                         | contract       | `capell-app/core`        | No plan                  |
| `PublicPageReadEligibilityRegistry`                 | registry       | `capell-app/core`        | No plan                  |
| `PublicPageTextRegistry`                            | registry       | `capell-app/core`        | No plan                  |
| `PublicRenderDataCacheDependencyRegistry`           | registry       | `capell-app/frontend`    | No plan                  |
| `PublicRenderDataContributor`                       | contract       | `capell-app/frontend`    | No plan                  |
| `PublicRenderDataContributorRegistry`               | registry       | `capell-app/frontend`    | Planned, no date         |
| `PublicationReadinessContributor`                   | contract       | `capell-app/core`        | No plan                  |
| `PublicationReadinessRegistry`                      | registry       | `capell-app/core`        | No plan                  |
| `RegistersExtensionBlueprintSubject`                | contract       | `capell-app/core`        | No plan                  |
| `RegistersExtensionOutboundEvent`                   | contract       | `capell-app/core`        | No plan                  |
| `RegistersExtensionPublicRenderData`                | contract       | `capell-app/core`        | No plan                  |
| `Reporter`                                          | contract       | `capell-app/core`        | No plan                  |
| `ScheduledPublicationRegistry`                      | registry       | `capell-app/core`        | Planned, no date         |
| `SchedulesPublicReadTransitions`                    | contract       | `capell-app/core`        | No plan                  |
| `SchedulesPublication`                              | contract       | `capell-app/core`        | No plan                  |
| `capell-admin:admin-tool-items`                     | tagged-service | `capell-app/admin`       | No plan                  |
| `capell-admin:header-menu-items`                    | tagged-service | `capell-app/admin`       | No plan                  |
| `capell.database.platform`                          | tagged-service | `capell-app/core`        | No plan                  |
| `capell.extension-health-checks`                    | tagged-service | `capell-app/core`        | No plan                  |
| `capell.frontend-route-reservation-contributor`     | tagged-service | `capell-app/core`        | No plan                  |
| `capell.frontend.component-contributor`             | tagged-service | `capell-app/frontend`    | No plan                  |
| `capell.frontend.public-render-data-contributor`    | tagged-service | `capell-app/frontend`    | No plan                  |
| `capell.frontend.widget-resource-usage-contributor` | tagged-service | `capell-app/frontend`    | No plan                  |
| `capell.health-checks`                              | tagged-service | `capell-app/core`        | Planned, no date         |
| `capell.interaction-target-capability-contributor`  | tagged-service | `capell-app/core`        | No plan                  |
| `capell.marketplace.composer-change-publisher`      | tagged-service | `capell-app/marketplace` | No plan                  |
| `capell.publication-readiness-contributor`          | tagged-service | `capell-app/core`        | No plan                  |
| `panels::sidebar.nav.end`                           | render-hook    | `capell-app/admin`       | No plan                  |
