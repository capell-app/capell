# Extension stability

Capell tracks 213 extension surfaces: 45 stable, 166 experimental and 2 internal. Generated from the [extension surface catalogue](extension-surface-catalog.md) by `scripts/build-extension-surface-catalog.php`; do not edit it by hand.

Build on a stable surface and it follows the deprecation promise in [Extension API versioning](extension-api-versioning.md). An experimental surface can change in a minor release, so depend on it only when you accept that. An internal surface is not an extension API.

## Stable surfaces

| Job                       | Surface                                              | Kind           | Owner                 |
| ------------------------- | ---------------------------------------------------- | -------------- | --------------------- |
| Project builds            | `InstallProjectBuildManifestAction`                  | action         | `capell-app/core`     |
| Project builds            | `CanonicalizeProjectBuildManifestSigningInputAction` | action         | `capell-app/core`     |
| Project builds            | `ValidateProjectBuildManifestBundleAction`           | action         | `capell-app/core`     |
| Project builds            | `VerifyProjectBuildManifestSignatureAction`          | action         | `capell-app/core`     |
| Project builds            | `VerifyProjectBuildTargetCompatibilityAction`        | action         | `capell-app/core`     |
| Project builds            | `ProjectBuildArtifactHandler`                        | contract       | `capell-app/core`     |
| Project builds            | `ProjectBuildPackageInstaller`                       | contract       | `capell-app/core`     |
| Project builds            | `ProjectBuildArtifactReferenceData`                  | dto            | `capell-app/core`     |
| Project builds            | `ProjectBuildCompatibilityData`                      | dto            | `capell-app/core`     |
| Project builds            | `ProjectBuildInstalledPackageData`                   | dto            | `capell-app/core`     |
| Project builds            | `ProjectBuildManifestData`                           | dto            | `capell-app/core`     |
| Project builds            | `ProjectBuildPackageData`                            | dto            | `capell-app/core`     |
| Project builds            | `ProjectBuildRouteData`                              | dto            | `capell-app/core`     |
| Project builds            | `ProjectBuildSignatureData`                          | dto            | `capell-app/core`     |
| Project builds            | `ProjectBuildSiteData`                               | dto            | `capell-app/core`     |
| Project builds            | `ProjectBuildSiteSpecReferenceData`                  | dto            | `capell-app/core`     |
| Project builds            | `ProjectBuildArtifactHandlerRegistry`                | registry       | `capell-app/core`     |
| Project builds            | `capell.project-build.artifact-handler`              | tagged-service | `capell-app/core`     |
| Cache invalidation        | `CacheInvalidationRule`                              | dto            | `capell-app/frontend` |
| Cache invalidation        | `CacheInvalidationRegistry`                          | registry       | `capell-app/frontend` |
| Cache invalidation        | `CacheInvalidationExecutor`                          | service        | `capell-app/frontend` |
| Render hooks              | `RenderHookRegistry`                                 | registry       | `capell-app/frontend` |
| Settings                  | `RegistersExtensionSetting`                          | contract       | `capell-app/core`     |
| Settings                  | `SettingsSchemaRegistry`                             | registry       | `capell-app/core`     |
| Content widgets           | `RegistersExtensionContentWidget`                    | contract       | `capell-app/core`     |
| Site specs                | `SiteSpecApplier`                                    | contract       | `capell-app/core`     |
| Site specs                | `capell.site-spec.applier`                           | tagged-service | `capell-app/core`     |
| Admin screens             | `AdminZoneContribution`                              | contract       | `capell-app/admin`    |
| Admin screens             | `AdminZoneContextData`                               | dto            | `capell-app/admin`    |
| Admin screens             | `AdminZoneContributionData`                          | dto            | `capell-app/admin`    |
| Admin screens             | `AdminZone`                                          | enum           | `capell-app/admin`    |
| Admin screens             | `AdminBridgeRegistrar`                               | registrar      | `capell-app/admin`    |
| Admin screens             | `AdminZoneRegistry`                                  | registry       | `capell-app/admin`    |
| Events                    | `PackageInstalled`                                   | event          | `capell-app/core`     |
| Reporting                 | `FailureCategory`                                    | enum           | `capell-app/core`     |
| Reporting                 | `Severity`                                           | enum           | `capell-app/core`     |
| Package setup and testing | `ExtensionContribution`                              | contract       | `capell-app/core`     |
| Package setup and testing | `RecordsExtensionContributionReceipt`                | contract       | `capell-app/core`     |
| Package setup and testing | `PackageLifecycleAction`                             | contract       | `capell-app/core`     |
| Package setup and testing | `ExtensionContributionData`                          | dto            | `capell-app/core`     |
| Package setup and testing | `ExtensionContributionReceiptData`                   | dto            | `capell-app/core`     |
| Package setup and testing | `ExtensionContributionTraceabilityData`              | dto            | `capell-app/core`     |
| Package setup and testing | `AbstractPackageServiceProvider`                     | provider       | `capell-app/core`     |
| Package setup and testing | `ExtensionTestHarness`                               | testing        | `capell-app/core`     |

## Experimental registries and contracts

Other experimental surfaces (data objects, enums, actions and support classes) are listed in the full catalogue.

| Surface                                             | Kind           | Owner                    | Expected to stabilise by |
| --------------------------------------------------- | -------------- | ------------------------ | ------------------------ |
| `AdminToolItem`                                     | contract       | `capell-app/admin`       | No plan                  |
| `DashboardActivityContributor`                      | contract       | `capell-app/admin`       | No plan                  |
| `DashboardAlertContributor`                         | contract       | `capell-app/admin`       | No plan                  |
| `DashboardApprovalsDataProvider`                    | contract       | `capell-app/admin`       | No plan                  |
| `DashboardAttentionContributor`                     | contract       | `capell-app/admin`       | No plan                  |
| `DashboardAttentionRecoveryContributor`             | contract       | `capell-app/admin`       | No plan                  |
| `DashboardAudienceWidget`                           | contract       | `capell-app/admin`       | No plan                  |
| `DashboardKpiContributor`                           | contract       | `capell-app/admin`       | No plan                  |
| `DashboardPageLanguageMatcher`                      | contract       | `capell-app/admin`       | No plan                  |
| `DashboardPageRankingProvider`                      | contract       | `capell-app/admin`       | No plan                  |
| `DashboardPublishingContributor`                    | contract       | `capell-app/admin`       | No plan                  |
| `DashboardPublishingHorizonContributor`             | contract       | `capell-app/admin`       | No plan                  |
| `DashboardVisitorsProvider`                         | contract       | `capell-app/admin`       | No plan                  |
| `DashboardWorkDataProvider`                         | contract       | `capell-app/admin`       | No plan                  |
| `FirstRunTaskContributor`                           | contract       | `capell-app/admin`       | No plan                  |
| `HeaderMenuItem`                                    | contract       | `capell-app/admin`       | No plan                  |
| `AdminSurfaceContributionRegistry`                  | registry       | `capell-app/admin`       | No plan                  |
| `panels::sidebar.nav.end`                           | render-hook    | `capell-app/admin`       | No plan                  |
| `capell-admin:admin-tool-items`                     | tagged-service | `capell-app/admin`       | No plan                  |
| `capell-admin:header-menu-items`                    | tagged-service | `capell-app/admin`       | No plan                  |
| `RegistersExtensionBlueprintSubject`                | contract       | `capell-app/core`        | No plan                  |
| `CollectsDailyMetrics`                              | contract       | `capell-app/core`        | No plan                  |
| `DatabasePlatform`                                  | contract       | `capell-app/core`        | No plan                  |
| `DatabaseProvisioner`                               | contract       | `capell-app/core`        | No plan                  |
| `DatabaseQueryDialect`                              | contract       | `capell-app/core`        | No plan                  |
| `DatabaseSchemaDialect`                             | contract       | `capell-app/core`        | No plan                  |
| `EvaluatesPublicPageReadCandidatesIndividually`     | contract       | `capell-app/core`        | No plan                  |
| `FingerprintsPublicReadRules`                       | contract       | `capell-app/core`        | No plan                  |
| `FrontendRouteReservationContributor`               | contract       | `capell-app/core`        | No plan                  |
| `ChecksExtensionHealth`                             | contract       | `capell-app/core`        | No plan                  |
| `InteractionTargetCapabilityContributor`            | contract       | `capell-app/core`        | No plan                  |
| `MetricScopeAuthorizer`                             | contract       | `capell-app/core`        | No plan                  |
| `HealthCheck`                                       | contract       | `capell-app/core`        | No plan                  |
| `RegistersExtensionOutboundEvent`                   | contract       | `capell-app/core`        | No plan                  |
| `PublicArtefactFence`                               | contract       | `capell-app/core`        | No plan                  |
| `PublicPageReadEligibility`                         | contract       | `capell-app/core`        | No plan                  |
| `RegistersExtensionPublicRenderData`                | contract       | `capell-app/core`        | No plan                  |
| `PublicationReadinessContributor`                   | contract       | `capell-app/core`        | No plan                  |
| `Reporter`                                          | contract       | `capell-app/core`        | No plan                  |
| `SchedulesPublicReadTransitions`                    | contract       | `capell-app/core`        | No plan                  |
| `SchedulesPublication`                              | contract       | `capell-app/core`        | No plan                  |
| `CapellCore`                                        | facade         | `capell-app/core`        | No plan                  |
| `CapellDatabase`                                    | facade         | `capell-app/core`        | No plan                  |
| `BlueprintSubjectRegistry`                          | registry       | `capell-app/core`        | No plan                  |
| `CacheDependencyRegistry`                           | registry       | `capell-app/core`        | The LTS after 1.0        |
| `DatabasePlatformRegistry`                          | registry       | `capell-app/core`        | No plan                  |
| `ExtensionOrderResolver`                            | registry       | `capell-app/core`        | No plan                  |
| `HealthCheckRegistry`                               | registry       | `capell-app/core`        | The LTS after 1.0        |
| `OutboundEventRegistry`                             | registry       | `capell-app/core`        | No plan                  |
| `PublicPageReadEligibilityRegistry`                 | registry       | `capell-app/core`        | No plan                  |
| `PublicationReadinessRegistry`                      | registry       | `capell-app/core`        | No plan                  |
| `ScheduledPublicationRegistry`                      | registry       | `capell-app/core`        | The LTS after 1.0        |
| `capell.database.platform`                          | tagged-service | `capell-app/core`        | No plan                  |
| `capell.extension-health-checks`                    | tagged-service | `capell-app/core`        | No plan                  |
| `capell.frontend-route-reservation-contributor`     | tagged-service | `capell-app/core`        | No plan                  |
| `capell.interaction-target-capability-contributor`  | tagged-service | `capell-app/core`        | No plan                  |
| `capell.health-checks`                              | tagged-service | `capell-app/core`        | The LTS after 1.0        |
| `capell.publication-readiness-contributor`          | tagged-service | `capell-app/core`        | No plan                  |
| `ApplicationNavigationResolver`                     | contract       | `capell-app/frontend`    | No plan                  |
| `FrontendComponentContributor`                      | contract       | `capell-app/frontend`    | No plan                  |
| `PublicRenderDataContributor`                       | contract       | `capell-app/frontend`    | No plan                  |
| `FrontendWidgetResourceUsageContributor`            | contract       | `capell-app/frontend`    | No plan                  |
| `ApplicationAreaRegistry`                           | registry       | `capell-app/frontend`    | No plan                  |
| `FrontendPackageDependencyRegistry`                 | registry       | `capell-app/frontend`    | No plan                  |
| `PublicRenderDataCacheDependencyRegistry`           | registry       | `capell-app/frontend`    | No plan                  |
| `PublicRenderDataContributorRegistry`               | registry       | `capell-app/frontend`    | The LTS after 1.0        |
| `capell.frontend.component-contributor`             | tagged-service | `capell-app/frontend`    | No plan                  |
| `capell.frontend.public-render-data-contributor`    | tagged-service | `capell-app/frontend`    | No plan                  |
| `capell.frontend.widget-resource-usage-contributor` | tagged-service | `capell-app/frontend`    | No plan                  |
| `MarketplaceComposerChangePublisher`                | contract       | `capell-app/marketplace` | No plan                  |
| `MarketplaceComposerRemovalAuthorizer`              | contract       | `capell-app/marketplace` | No plan                  |
| `MarketplaceComposerRequirementRemover`             | contract       | `capell-app/marketplace` | No plan                  |
| `capell.marketplace.composer-change-publisher`      | tagged-service | `capell-app/marketplace` | No plan                  |
