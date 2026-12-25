<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Extensions;

use Capell\Core\Actions\ProjectBuild\CanonicalizeProjectBuildManifestSigningInputAction;
use Capell\Core\Actions\ProjectBuild\InstallProjectBuildManifestAction;
use Capell\Core\Actions\ProjectBuild\ValidateProjectBuildManifestBundleAction;
use Capell\Core\Actions\ProjectBuild\VerifyProjectBuildManifestSignatureAction;
use Capell\Core\Actions\ProjectBuild\VerifyProjectBuildTargetCompatibilityAction;
use Capell\Core\Actions\PublicRead\PublishPublicArtefactAction;
use Capell\Core\Actions\PublicRead\ReconcilePublicReadProjectionsAction;
use Capell\Core\Actions\PublicRead\RecordPublicReadEligibilityChangeAction;
use Capell\Core\Actions\PublicRead\ResolvePublicPageTextAction;
use Capell\Core\Actions\Publishing\BuildPublicationLocaleStatusAction;
use Capell\Core\Actions\PublishOutboundEventAction;
use Capell\Core\Actions\Reporting\DispatchSignalAction;
use Capell\Core\Actions\Reporting\GetReportingHealthAction;
use Capell\Core\Actions\Reporting\GetReportingIncidentAction;
use Capell\Core\Actions\Reporting\ProcessReportingIncidentsAction;
use Capell\Core\Actions\Reporting\PruneReportingIncidentsAction;
use Capell\Core\Actions\Reporting\UpdateReportingIncidentAction;
use Capell\Core\Contracts\AnswersPathsBelow;
use Capell\Core\Contracts\Database\DatabasePlatform;
use Capell\Core\Contracts\Database\DatabaseProvisioner;
use Capell\Core\Contracts\Database\DatabaseQueryDialect;
use Capell\Core\Contracts\Database\DatabaseSchemaDialect;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RecordsExtensionContributionReceipt;
use Capell\Core\Contracts\Extensions\RegistersExtensionBlueprintSubject;
use Capell\Core\Contracts\Extensions\RegistersExtensionContentWidget;
use Capell\Core\Contracts\Extensions\RegistersExtensionOutboundEvent;
use Capell\Core\Contracts\Extensions\RegistersExtensionPublicRenderData;
use Capell\Core\Contracts\Extensions\RegistersExtensionSetting;
use Capell\Core\Contracts\FrontendRouteReservationContributor;
use Capell\Core\Contracts\Health\HealthCheck;
use Capell\Core\Contracts\InteractionTargetCapabilityContributor;
use Capell\Core\Contracts\Metrics\CollectsDailyMetrics;
use Capell\Core\Contracts\Metrics\MetricScopeAuthorizer;
use Capell\Core\Contracts\PackageLifecycleAction;
use Capell\Core\Contracts\ProjectBuild\ProjectBuildArtifactHandler;
use Capell\Core\Contracts\ProjectBuild\ProjectBuildManifestMigration;
use Capell\Core\Contracts\ProjectBuild\ProjectBuildPackageInstaller;
use Capell\Core\Contracts\PublicRead\EvaluatesPageReadsForVisitor;
use Capell\Core\Contracts\PublicRead\EvaluatesPublicPageReadCandidatesIndividually;
use Capell\Core\Contracts\PublicRead\FingerprintsPublicReadRules;
use Capell\Core\Contracts\PublicRead\HidesPublicPageText;
use Capell\Core\Contracts\PublicRead\KeepsRecordsOutOfLists;
use Capell\Core\Contracts\PublicRead\KnowsWhetherRecordsStayOutOfLists;
use Capell\Core\Contracts\PublicRead\PublicArtefactFence;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Contracts\PublicRead\SchedulesPublicReadTransitions;
use Capell\Core\Contracts\Publishing\PublicationReadinessContributor;
use Capell\Core\Contracts\Publishing\SchedulesPublication;
use Capell\Core\Contracts\Reporting\Reporter;
use Capell\Core\Contracts\SiteSpec\SiteSpecApplier;
use Capell\Core\Data\BlueprintSubjectDescriptorData;
use Capell\Core\Data\Database\DatabaseIndexDefinition;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Data\Extensions\ExtensionContributionReceiptData;
use Capell\Core\Data\Extensions\ExtensionOrderDiagnosticData;
use Capell\Core\Data\Extensions\ExtensionSurfaceCatalogEntryData;
use Capell\Core\Data\FrontendRouteReservationData;
use Capell\Core\Data\Health\HealthCheckResultData;
use Capell\Core\Data\Health\HealthReportData;
use Capell\Core\Data\Manifest\ExtensionContributionData;
use Capell\Core\Data\Manifest\ExtensionContributionTraceabilityData;
use Capell\Core\Data\Metrics\MetricCollectionResultData;
use Capell\Core\Data\Metrics\MetricDefinitionData;
use Capell\Core\Data\Metrics\MetricGovernanceData;
use Capell\Core\Data\Metrics\MetricIdentityData;
use Capell\Core\Data\Metrics\MetricReadContextData;
use Capell\Core\Data\Metrics\MetricRepresentationData;
use Capell\Core\Data\Metrics\MetricSampleData;
use Capell\Core\Data\Metrics\MetricScopeData;
use Capell\Core\Data\Metrics\MetricSemanticsData;
use Capell\Core\Data\Metrics\MetricValueData;
use Capell\Core\Data\OutboundEventDefinitionData;
use Capell\Core\Data\ProjectBuild\ProjectBuildArtifactReferenceData;
use Capell\Core\Data\ProjectBuild\ProjectBuildCompatibilityData;
use Capell\Core\Data\ProjectBuild\ProjectBuildInstalledPackageData;
use Capell\Core\Data\ProjectBuild\ProjectBuildManifestData;
use Capell\Core\Data\ProjectBuild\ProjectBuildPackageData;
use Capell\Core\Data\ProjectBuild\ProjectBuildRouteData;
use Capell\Core\Data\ProjectBuild\ProjectBuildSignatureData;
use Capell\Core\Data\ProjectBuild\ProjectBuildSiteData;
use Capell\Core\Data\ProjectBuild\ProjectBuildSiteSpecReferenceData;
use Capell\Core\Data\PublicRead\PublicPageTextData;
use Capell\Core\Data\PublicRead\PublicReadReconciliationData;
use Capell\Core\Data\PublicRead\PublicReadStampData;
use Capell\Core\Data\Publishing\PublicationLocaleStatusContextData;
use Capell\Core\Data\Publishing\PublicationLocaleStatusData;
use Capell\Core\Data\Publishing\PublicationReadinessCheckData;
use Capell\Core\Data\Publishing\PublicationReadinessContextData;
use Capell\Core\Data\Reporting\DispatchResultData;
use Capell\Core\Data\Reporting\RedactedSignalData;
use Capell\Core\Data\Reporting\ReportingHealthData;
use Capell\Core\Data\Reporting\ReportingIncidentData;
use Capell\Core\Data\Reporting\SignalData;
use Capell\Core\Enums\Database\DatabaseCapability;
use Capell\Core\Enums\Database\DatabaseDateOperation;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Enums\Database\DatabaseProvisioningResult;
use Capell\Core\Enums\Extensions\ExtensionSurfaceStability;
use Capell\Core\Enums\FrontendRouteReservationType;
use Capell\Core\Enums\Health\HealthSeverity;
use Capell\Core\Enums\Health\HealthStatus;
use Capell\Core\Enums\Metrics\MetricAggregation;
use Capell\Core\Enums\Metrics\MetricBackfillPolicy;
use Capell\Core\Enums\Metrics\MetricCollectionStatus;
use Capell\Core\Enums\Metrics\MetricDefinitionStatus;
use Capell\Core\Enums\Metrics\MetricGapPolicy;
use Capell\Core\Enums\Metrics\MetricReaderType;
use Capell\Core\Enums\Metrics\MetricScopeType;
use Capell\Core\Enums\Metrics\MetricSemantic;
use Capell\Core\Enums\Metrics\MetricSensitivity;
use Capell\Core\Enums\Metrics\MetricSource;
use Capell\Core\Enums\Metrics\MetricValueType;
use Capell\Core\Enums\Metrics\MetricVisibility;
use Capell\Core\Enums\MetricUnitEnum;
use Capell\Core\Enums\Reporting\DispatchStatus;
use Capell\Core\Enums\Reporting\FailureCategory;
use Capell\Core\Enums\Reporting\IncidentStatus;
use Capell\Core\Enums\Reporting\Severity;
use Capell\Core\Events\OutboundEventPublished;
use Capell\Core\Events\PackageInstalled;
use Capell\Core\Events\PublicReadEligibilityChanged;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Http\Middleware\CapPublicReadResponseCaching;
use Capell\Core\Support\BlueprintSubjectRegistry;
use Capell\Core\Support\Cache\CacheDependencyRegistry;
use Capell\Core\Support\Database\DatabasePlatformRegistry;
use Capell\Core\Support\Extensions\ExtensionOrderResolver;
use Capell\Core\Support\Extensions\ExtensionPosition;
use Capell\Core\Support\Health\HealthCheckRegistry;
use Capell\Core\Support\OutboundEventRegistry;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\ProjectBuild\ProjectBuildArtifactHandlerRegistry;
use Capell\Core\Support\ProjectBuild\ProjectBuildManifestSchema;
use Capell\Core\Support\PublicRead\PublicArtefactPermit;
use Capell\Core\Support\PublicRead\PublicListingRegistry;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Core\Support\PublicRead\PublicPageTextRegistry;
use Capell\Core\Support\PublicRead\PublicReadEligibilityRevision;
use Capell\Core\Support\PublicRead\PublicReadEligibilityState;
use Capell\Core\Support\PublicRead\PublicReadProjectionHeaders;
use Capell\Core\Support\PublicRead\PublicReadResponseStamps;
use Capell\Core\Support\PublicRead\PublicReadScanner;
use Capell\Core\Support\PublicRead\PublicReadWithdrawalSteps;
use Capell\Core\Support\Publishing\PublicationReadinessRegistry;
use Capell\Core\Support\Publishing\ScheduledPublicationRegistry;
use Capell\Core\Support\Reporting\LogChannelReporter;
use Capell\Core\Support\Settings\SettingsSchemaRegistry;
use Capell\Core\Testing\ExtensionTestHarness;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildExtensionSurfaceCatalogAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<ExtensionSurfaceCatalogEntryData>  $additionalEntries
     * @return list<ExtensionSurfaceCatalogEntryData>
     */
    public function handle(array $additionalEntries = []): array
    {
        $entries = [...$this->foundationEntries(), ...$additionalEntries];
        $indexed = [];

        foreach ($entries as $entry) {
            throw_if($entry->id === '' || $entry->ownerPackage === '' || $entry->summary === '', InvalidArgumentException::class, 'Extension surface entries require an ID, owner, and summary.');

            if (isset($indexed[$entry->id])) {
                throw new InvalidArgumentException(sprintf('Duplicate extension surface ID [%s].', $entry->id));
            }

            if ($entry->stability === ExtensionSurfaceStability::Stable && $entry->contractTestId === null) {
                throw new InvalidArgumentException(sprintf('Stable extension surface [%s] requires a contract test ID.', $entry->id));
            }

            $indexed[$entry->id] = $entry;
        }

        uasort($indexed, static fn (ExtensionSurfaceCatalogEntryData $left, ExtensionSurfaceCatalogEntryData $right): int => [
            $left->ownerPackage, $left->kind, $left->id,
        ] <=> [$right->ownerPackage, $right->kind, $right->id]);

        return array_values($indexed);
    }

    /** @return list<ExtensionSurfaceCatalogEntryData> */
    private function foundationEntries(): array
    {
        return [
            $this->entry('core.contract.extension-contribution', 'contract', ExtensionContribution::class, ExtensionSurfaceStability::Stable, 'Core contribution boundary.', 'core.extension-contribution'),
            $this->entry('core.contract.blueprint-subject', 'contract', RegistersExtensionBlueprintSubject::class, ExtensionSurfaceStability::Experimental, 'Package-owned blueprint subject contribution boundary.'),
            $this->entry('core.contract.outbound-event', 'contract', RegistersExtensionOutboundEvent::class, ExtensionSurfaceStability::Experimental, 'Package-owned outbound event contribution boundary.'),
            $this->entry('core.contract.public-render-data', 'contract', RegistersExtensionPublicRenderData::class, ExtensionSurfaceStability::Experimental, 'Package-owned public render-data contribution marker.'),
            $this->entry('core.dto.blueprint-subject-descriptor', 'dto', BlueprintSubjectDescriptorData::class, ExtensionSurfaceStability::Experimental, 'Typed blueprint subject metadata.'),
            $this->entry('core.registry.blueprint-subject', 'registry', BlueprintSubjectRegistry::class, ExtensionSurfaceStability::Experimental, 'Runtime blueprint subject registry.'),
            $this->entry('core.dto.outbound-event-definition', 'dto', OutboundEventDefinitionData::class, ExtensionSurfaceStability::Experimental, 'Typed outbound event definition.'),
            $this->entry('core.dto.health-check-result', 'dto', HealthCheckResultData::class, ExtensionSurfaceStability::Experimental, 'Safe typed operational health check result.'),
            $this->entry('core.dto.health-report', 'dto', HealthReportData::class, ExtensionSurfaceStability::Experimental, 'Deterministic operational health report.'),
            $this->entry('core.dto.reporting-signal', 'dto', SignalData::class, ExtensionSurfaceStability::Experimental, 'Immutable raw operational signal input.', 'core.reporting-signal'),
            $this->entry('core.dto.reporting-redacted-signal', 'dto', RedactedSignalData::class, ExtensionSurfaceStability::Experimental, 'Immutable redacted payload accepted by reporting transports.', 'core.reporting-signal'),
            $this->entry('core.dto.reporting-result', 'dto', DispatchResultData::class, ExtensionSurfaceStability::Experimental, 'Reporting delivery, suppression and fallback outcome.', 'core.reporting-dispatch'),
            $this->entry('core.action.reporting-dispatch', 'action', DispatchSignalAction::class, ExtensionSurfaceStability::Experimental, 'Configured signal dispatch with cooldown and safe log fallback.', 'core.reporting-dispatch'),
            $this->entry('core.action.reporting-incident', 'action', GetReportingIncidentAction::class, ExtensionSurfaceStability::Experimental, 'Private redacted incident state and delivery receipts.', 'core.reporting-operator-routing'),
            $this->entry('core.action.reporting-transition', 'action', UpdateReportingIncidentAction::class, ExtensionSurfaceStability::Experimental, 'Assigned-operator acknowledgement and resolution.', 'core.reporting-operator-routing'),
            $this->entry('core.action.reporting-process', 'action', ProcessReportingIncidentsAction::class, ExtensionSurfaceStability::Experimental, 'Bounded retry and backup escalation processing.', 'core.reporting-operator-routing'),
            $this->entry('core.action.reporting-prune', 'action', PruneReportingIncidentsAction::class, ExtensionSurfaceStability::Experimental, 'Bounded retention of resolved incidents.', 'core.reporting-operator-routing'),
            $this->entry('core.action.reporting-health', 'action', GetReportingHealthAction::class, ExtensionSurfaceStability::Experimental, 'Aggregate health status without incident payloads.', 'core.reporting-operator-routing'),
            $this->entry('core.dto.reporting-incident', 'dto', ReportingIncidentData::class, ExtensionSurfaceStability::Experimental, 'Immutable operational incident snapshot.', 'core.reporting-operator-routing'),
            $this->entry('core.dto.reporting-health', 'dto', ReportingHealthData::class, ExtensionSurfaceStability::Experimental, 'Aggregate non-cacheable health endpoint payload.', 'core.reporting-operator-routing'),
            $this->entry('core.enum.reporting-incident-status', 'enum', IncidentStatus::class, ExtensionSurfaceStability::Experimental, 'Open, acknowledged, escalated and resolved incident states.', 'core.reporting-operator-routing'),
            $this->entry('core.contract.reporter', 'contract', Reporter::class, ExtensionSurfaceStability::Experimental, 'Vendor-neutral operational signal delivery boundary.', 'core.reporting-dispatch'),
            $this->entry('core.support.log-channel-reporter', 'support', LogChannelReporter::class, ExtensionSurfaceStability::Experimental, 'Structured JSON delivery through the configured Laravel log channel.', 'core.reporting-dispatch'),
            $this->entry('core.config.reporting', 'config', 'capell-reporting', ExtensionSurfaceStability::Experimental, 'Reporting defaults, category and exact signal policies, and opt-in transports.', 'core.reporting-dispatch'),
            $this->entry('core.enum.failure-category', 'enum', FailureCategory::class, ExtensionSurfaceStability::Stable, 'Stable operational failure category values.', 'core.reporting-signal'),
            $this->entry('core.enum.reporting-severity', 'enum', Severity::class, ExtensionSurfaceStability::Stable, 'Stable PSR log-level severity values.', 'core.reporting-signal'),
            $this->entry('core.enum.reporting-status', 'enum', DispatchStatus::class, ExtensionSurfaceStability::Experimental, 'Signal dispatch outcomes.', 'core.reporting-dispatch'),
            $this->entry('core.registry.outbound-event', 'registry', OutboundEventRegistry::class, ExtensionSurfaceStability::Experimental, 'Boot-time outbound event definition registry.'),
            $this->entry('core.action.publish-outbound-event', 'action', PublishOutboundEventAction::class, ExtensionSurfaceStability::Experimental, 'Single typed outbound event publication path.'),
            $this->entry('core.event.outbound-event-published', 'event', OutboundEventPublished::class, ExtensionSurfaceStability::Experimental, 'Announced outbound event with typed payload.'),
            $this->entry('core.contract.database-platform', 'contract', DatabasePlatform::class, ExtensionSurfaceStability::Experimental, 'Database family metadata and dialect boundary.'),
            $this->entry('core.contract.database-provisioner', 'contract', DatabaseProvisioner::class, ExtensionSurfaceStability::Experimental, 'Installer database provisioning boundary.'),
            $this->entry('core.contract.database-query-dialect', 'contract', DatabaseQueryDialect::class, ExtensionSurfaceStability::Experimental, 'Portable SQL expression boundary.'),
            $this->entry('core.contract.database-schema-dialect', 'contract', DatabaseSchemaDialect::class, ExtensionSurfaceStability::Experimental, 'Portable database schema capability boundary.'),
            $this->entry('core.contract.public-page-read-eligibility', 'contract', PublicPageReadEligibility::class, ExtensionSurfaceStability::Experimental, 'Package-owned anonymous public-read eligibility for page addresses in public projections.'),
            $this->entry('core.registry.public-page-read-eligibility', 'registry', PublicPageReadEligibilityRegistry::class, ExtensionSurfaceStability::Experimental, 'Fail-closed public-read eligibility registry consulted by public page projections.'),
            $this->entry('core.contract.evaluates-page-reads-for-visitor', 'contract', EvaluatesPageReadsForVisitor::class, ExtensionSurfaceStability::Experimental, 'Optional answer of an eligibility contributor for the visitor who is asking, for lists on a closed page.'),
            $this->entry('core.contract.keeps-records-out-of-lists', 'contract', KeepsRecordsOutOfLists::class, ExtensionSurfaceStability::Experimental, 'Package-owned answer to which open records stay out of public lists.'),
            $this->entry('core.contract.knows-whether-records-stay-out-of-lists', 'contract', KnowsWhetherRecordsStayOutOfLists::class, ExtensionSurfaceStability::Experimental, 'Optional cheap answer to whether any record stays out of public lists.'),
            $this->entry('core.registry.public-listing', 'registry', PublicListingRegistry::class, ExtensionSurfaceStability::Experimental, 'Record types that can be open and stay out of lists; asked through the public-read eligibility registry.'),
            $this->entry('core.contract.hides-public-page-text', 'contract', HidesPublicPageText::class, ExtensionSurfaceStability::Experimental, "Package-owned answer to whether a page's own text is hidden from visitors."),
            $this->entry('core.registry.public-page-text', 'registry', PublicPageTextRegistry::class, ExtensionSurfaceStability::Experimental, "Fail-closed registry of packages that can hide a page's own text."),
            $this->entry('core.action.resolve-public-page-text', 'action', ResolvePublicPageTextAction::class, ExtensionSurfaceStability::Experimental, 'The body, summary and description of a page that may be published outside the rendered page.'),
            $this->entry('core.dto.public-page-text', 'dto', PublicPageTextData::class, ExtensionSurfaceStability::Experimental, 'Page text visitors may read.'),
            $this->entry('core.contract.evaluates-public-page-read-candidates-individually', 'contract', EvaluatesPublicPageReadCandidatesIndividually::class, ExtensionSurfaceStability::Experimental, 'Default one-at-a-time batch evaluation for public-read eligibility contributors.'),
            $this->entry('core.action.record-public-read-eligibility-change', 'action', RecordPublicReadEligibilityChangeAction::class, ExtensionSurfaceStability::Experimental, 'Advances the public-read eligibility revision when access rules change without a page save.'),
            $this->entry('core.action.publish-public-artefact', 'action', PublishPublicArtefactAction::class, ExtensionSurfaceStability::Experimental, 'Only path for writing copies served without Laravel; checks eligibility under the store lock.'),
            $this->entry('core.support.public-read-withdrawal-steps', 'support', PublicReadWithdrawalSteps::class, ExtensionSurfaceStability::Experimental, 'Register an idempotent withdrawal step per store; the reconciler runs it per site until its copies match the current rules.'),
            $this->entry('core.support.public-artefact-permit', 'support', PublicArtefactPermit::class, ExtensionSurfaceStability::Experimental, 'Proof a write runs inside the publication action; artefact stores require it.'),
            $this->entry('core.contract.fingerprints-public-read-rules', 'contract', FingerprintsPublicReadRules::class, ExtensionSurfaceStability::Experimental, "Digest of a contributor's stored rule inputs, so a change nobody announced is still detected."),
            $this->entry('core.action.reconcile-public-read-projections', 'action', ReconcilePublicReadProjectionsAction::class, ExtensionSurfaceStability::Experimental, 'Source of truth for withdrawal: repairs the revision and withdraws stores built under another stamp.'),
            $this->entry('core.dto.public-read-reconciliation', 'dto', PublicReadReconciliationData::class, ExtensionSurfaceStability::Experimental, 'What one reconciliation run withdrew and which store withdrawals failed.'),
            $this->entry('core.support.public-read-response-stamps', 'support', PublicReadResponseStamps::class, ExtensionSurfaceStability::Experimental, 'Sites whose public-read rules the current request consulted.'),
            $this->entry('core.support.cap-public-read-response-caching', 'support', CapPublicReadResponseCaching::class, ExtensionSurfaceStability::Experimental, 'Global rule bounding cache lifetimes and validators of responses built from public-read decisions.'),
            $this->entry('core.contract.public-artefact-fence', 'contract', PublicArtefactFence::class, ExtensionSurfaceStability::Experimental, "An out-of-band artefact store's lease-free lock, shared by its writes and withdrawals."),
            $this->entry('core.event.public-read-eligibility-changed', 'event', PublicReadEligibilityChanged::class, ExtensionSurfaceStability::Experimental, 'Signals that stored public projections must be withdrawn or regenerated.'),
            $this->entry('core.contract.schedules-public-read-transitions', 'contract', SchedulesPublicReadTransitions::class, ExtensionSurfaceStability::Experimental, "Earliest scheduled change to a contributor's public-read decisions, bounding stored projections."),
            $this->entry('core.contract.answers-paths-below', 'contract', AnswersPathsBelow::class, ExtensionSurfaceStability::Experimental, 'A page whose type declares url_params, saying which paths below its own address exist.'),
            $this->entry('core.contract.schedules-publication', 'contract', SchedulesPublication::class, ExtensionSurfaceStability::Experimental, 'A package model with its own visible_from and visible_until, naming the surrogate keys the scheduled-publication sweep purges.'),
            $this->entry('core.registry.cache-dependency', 'registry', CacheDependencyRegistry::class, ExtensionSurfaceStability::Experimental, 'Boot-time model cache dependencies a package declares without depending on Frontend.'),
            $this->entry('core.registry.scheduled-publication', 'registry', ScheduledPublicationRegistry::class, ExtensionSurfaceStability::Experimental, 'Boot-time registry of package models the scheduled-publication sweep watches.'),
            $this->entry('core.dto.public-read-stamp', 'dto', PublicReadStampData::class, ExtensionSurfaceStability::Experimental, 'Public-read rules a stored projection was built under: revision and validity.'),
            $this->entry('core.support.public-read-eligibility-state', 'support', PublicReadEligibilityState::class, ExtensionSurfaceStability::Experimental, 'Stamps stored public projections and decides whether a stored copy is still current.'),
            $this->entry('core.support.public-read-projection-headers', 'support', PublicReadProjectionHeaders::class, ExtensionSurfaceStability::Experimental, 'Revalidation headers and eligibility-aware validators for public projections.'),
            $this->entry('core.support.public-read-scanner', 'support', PublicReadScanner::class, ExtensionSurfaceStability::Experimental, 'Bounded, cursor-continued paging of publicly readable entries.'),
            $this->entry('core.support.public-read-eligibility-revision', 'support', PublicReadEligibilityRevision::class, ExtensionSurfaceStability::Experimental, 'Opaque revision that stored public projections include in their identity.'),
            $this->entry('core.contract.frontend-route-reservation-contributor', 'contract', FrontendRouteReservationContributor::class, ExtensionSurfaceStability::Experimental, 'Typed frontend route reservation contributions.'),
            $this->entry('core.contract.health-check', 'contract', ChecksExtensionHealth::class, ExtensionSurfaceStability::Experimental, 'Typed extension health checks.'),
            $this->entry('core.contract.operational-health-check', 'contract', HealthCheck::class, ExtensionSurfaceStability::Experimental, 'Bounded operational health check boundary.'),
            $this->entry('core.contract.interaction-target-capability-contributor', 'contract', InteractionTargetCapabilityContributor::class, ExtensionSurfaceStability::Experimental, 'Typed interaction target capability contributions.'),
            $this->entry('core.contract.collects-daily-metrics', 'contract', CollectsDailyMetrics::class, ExtensionSurfaceStability::Experimental, 'Typed daily metric collection boundary.'),
            $this->entry('core.contract.metric-scope-authorizer', 'contract', MetricScopeAuthorizer::class, ExtensionSurfaceStability::Experimental, 'Metric scope read authorisation boundary.'),
            $this->entry('core.contract.project-build-artifact-handler', 'contract', ProjectBuildArtifactHandler::class, ExtensionSurfaceStability::Stable, 'Package-owned project artifact verification boundary.', 'core.project-build-artifact-handler'),
            $this->entry('core.contract.project-build-package-installer', 'contract', ProjectBuildPackageInstaller::class, ExtensionSurfaceStability::Stable, 'Consumer-owned exact package acquisition and installed-release evidence boundary.', 'core.project-build-manifest-install'),
            $this->entry('core.action.install-project-build-manifest', 'action', InstallProjectBuildManifestAction::class, ExtensionSurfaceStability::Stable, 'Target-compatible ordered package installation followed by deterministic SiteSpec application.', 'core.project-build-manifest-install'),
            $this->entry('core.action.verify-project-build-target', 'action', VerifyProjectBuildTargetCompatibilityAction::class, ExtensionSurfaceStability::Stable, 'Fail-closed Capell, PHP, and platform compatibility verification for project build targets.', 'core.project-build-manifest-install'),
            $this->entry('core.action.project-build-signing-input', 'action', CanonicalizeProjectBuildManifestSigningInputAction::class, ExtensionSurfaceStability::Stable, 'Canonical detached-signature input for portable project manifests.', 'core.project-build-manifest-signing'),
            $this->entry('core.action.validate-project-build-bundle', 'action', ValidateProjectBuildManifestBundleAction::class, ExtensionSurfaceStability::Stable, 'Fail-closed signature and artifact validation for portable project manifests.', 'core.project-build-manifest-bundle'),
            $this->entry('core.action.verify-project-build-signature', 'action', VerifyProjectBuildManifestSignatureAction::class, ExtensionSurfaceStability::Stable, 'Ed25519 verification for portable project manifests.', 'core.project-build-manifest-signing'),
            $this->entry('core.action.build-publication-locale-status', 'action', BuildPublicationLocaleStatusAction::class, ExtensionSurfaceStability::Experimental, 'Typed locale-scoped publication status projection.'),
            $this->entry('core.contract.site-spec-applier', 'contract', SiteSpecApplier::class, ExtensionSurfaceStability::Stable, 'Package-owned SiteSpec application boundary.', 'core.site-spec-applier'),
            $this->entry('core.contract.publication-readiness-contributor', 'contract', PublicationReadinessContributor::class, ExtensionSurfaceStability::Experimental, 'Package-owned publication readiness checks for publishable records.'),
            $this->entry('core.facade.capell-core', 'facade', CapellCore::class, ExtensionSurfaceStability::Experimental, 'Runtime package and model registry facade.'),
            $this->entry('core.facade.capell-database', 'facade', CapellDatabase::class, ExtensionSurfaceStability::Experimental, 'Static database platform resolution facade.'),
            $this->entry('core.dto.database-index-definition', 'dto', DatabaseIndexDefinition::class, ExtensionSurfaceStability::Experimental, 'Portable database index definition.'),
            $this->entry('core.dto.sql-fragment', 'dto', SqlFragment::class, ExtensionSurfaceStability::Experimental, 'Bound SQL fragment shared by database dialect contracts.'),
            $this->entry('core.dto.extension-contribution', 'dto', ExtensionContributionData::class, ExtensionSurfaceStability::Stable, 'Typed manifest contribution data.', 'core.extension-contribution-data'),
            $this->entry('core.dto.frontend-route-reservation', 'dto', FrontendRouteReservationData::class, ExtensionSurfaceStability::Experimental, 'Typed frontend route reservation data.'),
            $this->entry('core.dto.metric-collection-result', 'dto', MetricCollectionResultData::class, ExtensionSurfaceStability::Experimental, 'Typed metric collection result.'),
            $this->entry('core.dto.metric-definition', 'dto', MetricDefinitionData::class, ExtensionSurfaceStability::Experimental, 'Versioned metric definition.'),
            $this->entry('core.dto.metric-governance', 'dto', MetricGovernanceData::class, ExtensionSurfaceStability::Experimental, 'Metric source and access governance.'),
            $this->entry('core.dto.metric-identity', 'dto', MetricIdentityData::class, ExtensionSurfaceStability::Experimental, 'Package-owned metric identity.'),
            $this->entry('core.dto.metric-read-context', 'dto', MetricReadContextData::class, ExtensionSurfaceStability::Experimental, 'Explicit metric read context.'),
            $this->entry('core.dto.metric-representation', 'dto', MetricRepresentationData::class, ExtensionSurfaceStability::Experimental, 'Fixed metric numeric representation.'),
            $this->entry('core.dto.metric-sample', 'dto', MetricSampleData::class, ExtensionSurfaceStability::Experimental, 'Typed daily metric sample.'),
            $this->entry('core.dto.metric-scope', 'dto', MetricScopeData::class, ExtensionSurfaceStability::Experimental, 'Portable metric scope.'),
            $this->entry('core.dto.metric-semantics', 'dto', MetricSemanticsData::class, ExtensionSurfaceStability::Experimental, 'Metric aggregation and gap semantics.'),
            $this->entry('core.dto.metric-value', 'dto', MetricValueData::class, ExtensionSurfaceStability::Experimental, 'Lossless metric numeric value.'),
            $this->entry('core.contract.extension-contribution-receipt', 'contract', RecordsExtensionContributionReceipt::class, ExtensionSurfaceStability::Stable, 'Neutral runtime contribution receipt boundary.', 'core.extension-contribution-receipt'),
            $this->entry('core.dto.extension-contribution-receipt', 'dto', ExtensionContributionReceiptData::class, ExtensionSurfaceStability::Stable, 'Typed runtime contribution receipt.', 'core.extension-contribution-receipt'),
            $this->entry('core.dto.extension-contribution-traceability', 'dto', ExtensionContributionTraceabilityData::class, ExtensionSurfaceStability::Stable, 'Typed manifest runtime traceability envelope.', 'core.extension-contribution-traceability'),
            $this->entry('core.dto.extension-order-diagnostic', 'dto', ExtensionOrderDiagnosticData::class, ExtensionSurfaceStability::Experimental, 'Structured ordering fallback diagnostic.'),
            $this->entry('core.dto.extension-position', 'value-object', ExtensionPosition::class, ExtensionSurfaceStability::Experimental, 'Filament-neutral relative extension position.'),
            $this->entry('core.registry.extension-order-resolver', 'registry', ExtensionOrderResolver::class, ExtensionSurfaceStability::Experimental, 'Deterministic shared extension ordering resolver.'),
            $this->entry('core.dto.project-build-artifact-reference', 'dto', ProjectBuildArtifactReferenceData::class, ExtensionSurfaceStability::Stable, 'Typed portable project build artifact reference.', 'core.project-build-manifest-data'),
            $this->entry('core.dto.project-build-compatibility', 'dto', ProjectBuildCompatibilityData::class, ExtensionSurfaceStability::Stable, 'Typed portable project build compatibility requirements.', 'core.project-build-manifest-data'),
            $this->entry('core.dto.project-build-installed-package', 'dto', ProjectBuildInstalledPackageData::class, ExtensionSurfaceStability::Stable, 'Verified installed package release evidence for project build consumers.', 'core.project-build-manifest-install'),
            $this->entry('core.dto.project-build-manifest', 'dto', ProjectBuildManifestData::class, ExtensionSurfaceStability::Stable, 'Typed portable project build manifest envelope.', 'core.project-build-manifest-data'),
            $this->entry('core.dto.project-build-package', 'dto', ProjectBuildPackageData::class, ExtensionSurfaceStability::Stable, 'Typed portable project build package reference.', 'core.project-build-manifest-data'),
            $this->entry('core.dto.project-build-route', 'dto', ProjectBuildRouteData::class, ExtensionSurfaceStability::Stable, 'Typed portable project build route.', 'core.project-build-manifest-data'),
            $this->entry('core.dto.project-build-signature', 'dto', ProjectBuildSignatureData::class, ExtensionSurfaceStability::Stable, 'Typed portable project build signature.', 'core.project-build-manifest-data'),
            $this->entry('core.dto.project-build-site', 'dto', ProjectBuildSiteData::class, ExtensionSurfaceStability::Stable, 'Typed portable project build site.', 'core.project-build-manifest-data'),
            $this->entry('core.dto.project-build-site-spec-reference', 'dto', ProjectBuildSiteSpecReferenceData::class, ExtensionSurfaceStability::Stable, 'Typed portable project build SiteSpec reference.', 'core.project-build-manifest-data'),
            $this->entry('core.dto.publication-readiness-check', 'dto', PublicationReadinessCheckData::class, ExtensionSurfaceStability::Experimental, 'Typed publication readiness check result.'),
            $this->entry('core.dto.publication-readiness-context', 'dto', PublicationReadinessContextData::class, ExtensionSurfaceStability::Experimental, 'Explicit site and language context for publication readiness.'),
            $this->entry('core.dto.publication-locale-status-context', 'dto', PublicationLocaleStatusContextData::class, ExtensionSurfaceStability::Experimental, 'Explicit publishable record, site, language, and clock context for publication status.'),
            $this->entry('core.dto.publication-locale-status', 'dto', PublicationLocaleStatusData::class, ExtensionSurfaceStability::Experimental, 'Canonical locale-scoped publication visibility status.'),
            $this->entry('core.enum.frontend-route-reservation-type', 'enum', FrontendRouteReservationType::class, ExtensionSurfaceStability::Experimental, 'Supported frontend route reservation types.'),
            $this->entry('core.enum.health-severity', 'enum', HealthSeverity::class, ExtensionSurfaceStability::Experimental, 'Operational health impact severities.'),
            $this->entry('core.enum.health-status', 'enum', HealthStatus::class, ExtensionSurfaceStability::Experimental, 'Operational health outcomes.'),
            $this->entry('core.enum.database-capability', 'enum', DatabaseCapability::class, ExtensionSurfaceStability::Experimental, 'Portable database schema capabilities.'),
            $this->entry('core.enum.database-date-operation', 'enum', DatabaseDateOperation::class, ExtensionSurfaceStability::Experimental, 'Portable database date operations.'),
            $this->entry('core.enum.database-family', 'enum', DatabaseFamily::class, ExtensionSurfaceStability::Experimental, 'Supported database families.'),
            $this->entry('core.enum.database-provisioning-result', 'enum', DatabaseProvisioningResult::class, ExtensionSurfaceStability::Experimental, 'Database provisioning outcomes.'),
            $this->entry('core.enum.metric-aggregation', 'enum', MetricAggregation::class, ExtensionSurfaceStability::Experimental, 'Supported metric aggregations.'),
            $this->entry('core.enum.metric-backfill-policy', 'enum', MetricBackfillPolicy::class, ExtensionSurfaceStability::Experimental, 'Supported metric backfill policies.'),
            $this->entry('core.enum.metric-collection-status', 'enum', MetricCollectionStatus::class, ExtensionSurfaceStability::Experimental, 'Metric collection outcomes.'),
            $this->entry('core.enum.metric-definition-status', 'enum', MetricDefinitionStatus::class, ExtensionSurfaceStability::Experimental, 'Metric definition lifecycle states.'),
            $this->entry('core.enum.metric-gap-policy', 'enum', MetricGapPolicy::class, ExtensionSurfaceStability::Experimental, 'Supported metric gap policies.'),
            $this->entry('core.enum.metric-reader-type', 'enum', MetricReaderType::class, ExtensionSurfaceStability::Experimental, 'Metric reader identity types.'),
            $this->entry('core.enum.metric-scope-type', 'enum', MetricScopeType::class, ExtensionSurfaceStability::Experimental, 'Supported portable metric scopes.'),
            $this->entry('core.enum.metric-semantic', 'enum', MetricSemantic::class, ExtensionSurfaceStability::Experimental, 'Supported metric semantic types.'),
            $this->entry('core.enum.metric-sensitivity', 'enum', MetricSensitivity::class, ExtensionSurfaceStability::Experimental, 'Metric sensitivity classifications.'),
            $this->entry('core.enum.metric-source', 'enum', MetricSource::class, ExtensionSurfaceStability::Experimental, 'Metric source kinds.'),
            $this->entry('core.enum.metric-unit', 'enum', MetricUnitEnum::class, ExtensionSurfaceStability::Experimental, 'Supported metric units.'),
            $this->entry('core.enum.metric-value-type', 'enum', MetricValueType::class, ExtensionSurfaceStability::Experimental, 'Lossless metric value representations.'),
            $this->entry('core.enum.metric-visibility', 'enum', MetricVisibility::class, ExtensionSurfaceStability::Experimental, 'Metric visibility boundaries.'),
            $this->entry('core.event.package-installed', 'event', PackageInstalled::class, ExtensionSurfaceStability::Stable, 'Package lifecycle completion event.', 'core.package-installed-event'),
            $this->entry('core.tag.extension-health', 'tagged-service', 'capell.extension-health-checks', ExtensionSurfaceStability::Experimental, 'Container tag for extension health checks.'),
            $this->entry('core.tag.operational-health-check', 'tagged-service', HealthCheck::TAG, ExtensionSurfaceStability::Experimental, 'Container tag for bounded operational health checks.'),
            $this->entry('core.tag.frontend-route-reservation-contributor', 'tagged-service', FrontendRouteReservationContributor::TAG, ExtensionSurfaceStability::Experimental, 'Container tag for frontend route reservation contributors.'),
            $this->entry('core.tag.interaction-target-capability-contributor', 'tagged-service', InteractionTargetCapabilityContributor::TAG, ExtensionSurfaceStability::Experimental, 'Container tag for interaction target capability contributors.'),
            $this->entry('core.tag.project-build-artifact-handler', 'tagged-service', ProjectBuildArtifactHandler::TAG, ExtensionSurfaceStability::Stable, 'Container tag for project build artifact handlers.', 'core.project-build-artifact-handler-registration'),
            $this->entry('core.tag.site-spec-applier', 'tagged-service', SiteSpecApplier::TAG, ExtensionSurfaceStability::Stable, 'Container tag for SiteSpec appliers.', 'core.site-spec-applier-registration'),
            $this->entry('core.tag.publication-readiness-contributor', 'tagged-service', PublicationReadinessContributor::TAG, ExtensionSurfaceStability::Experimental, 'Container tag for publication readiness contributors.'),
            $this->entry('core.registry.project-build-artifact-handler', 'registry', ProjectBuildArtifactHandlerRegistry::class, ExtensionSurfaceStability::Stable, 'Runtime registry for portable project build artifact handlers.', 'core.project-build-artifact-handler-registry'),
            $this->entry('core.registry.database-platform', 'registry', DatabasePlatformRegistry::class, ExtensionSurfaceStability::Experimental, 'Single runtime database platform resolution seam.'),
            $this->entry('core.registry.operational-health-check', 'registry', HealthCheckRegistry::class, ExtensionSurfaceStability::Experimental, 'Deterministic operational health check registry.'),
            $this->entry('core.registry.publication-readiness', 'registry', PublicationReadinessRegistry::class, ExtensionSurfaceStability::Experimental, 'Ordered runtime publication readiness contributor registry.'),
            $this->entry('core.tag.database-platform', 'tagged-service', DatabasePlatform::TAG, ExtensionSurfaceStability::Experimental, 'Container tag for database platform adapters.'),
            $this->entry('core.config.roles-administrator', 'config', 'capell.roles.administrator', ExtensionSurfaceStability::Experimental, 'Configured Administrator role name.'),
            $this->entry('admin.contract.admin-tool-item', 'contract', 'Capell\\Admin\\Contracts\\AdminTools\\AdminToolItem', ExtensionSurfaceStability::Experimental, 'Typed admin header tool contribution boundary.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.header-menu-item', 'contract', 'Capell\\Admin\\Contracts\\AdminTools\\HeaderMenuItem', ExtensionSurfaceStability::Experimental, 'Admin header Tools menu entry for every admin user, switchable site-wide in the admin settings.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.admin-zone-contribution', 'contract', 'Capell\\Admin\\Contracts\\AdminZoneContribution', ExtensionSurfaceStability::Stable, 'Typed stable Admin zone contribution boundary.', 'admin.admin-zone-registry', owner: 'capell-app/admin'),
            $this->entry('admin.dto.admin-zone-context', 'dto', 'Capell\\Admin\\Data\\AdminZoneContextData', ExtensionSurfaceStability::Stable, 'Explicit Admin zone render context.', 'admin.admin-zone-registry', owner: 'capell-app/admin'),
            $this->entry('admin.dto.admin-zone-contribution', 'dto', 'Capell\\Admin\\Data\\AdminZoneContributionData', ExtensionSurfaceStability::Stable, 'Owner-aware typed Admin zone contribution.', 'admin.admin-zone-registry', owner: 'capell-app/admin'),
            $this->entry('admin.enum.admin-zone', 'enum', 'Capell\\Admin\\Enums\\AdminZone', ExtensionSurfaceStability::Stable, 'Stable Admin zone vocabulary.', 'admin.admin-zone-registry', owner: 'capell-app/admin'),
            $this->entry('admin.registry.admin-zone', 'registry', 'Capell\\Admin\\Support\\AdminZoneRegistry', ExtensionSurfaceStability::Stable, 'Deterministic, permission-aware Admin zone composition.', 'admin.admin-zone-registry', owner: 'capell-app/admin'),
            $this->entry('admin.registrar.admin-zone', 'registrar', 'Capell\\Admin\\Support\\Bridges\\AdminBridgeRegistrar', ExtensionSurfaceStability::Stable, 'Registers package contributions to stable Admin zones.', 'admin.admin-zone-registrar', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-approvals-data-provider', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardApprovalsDataProvider', ExtensionSurfaceStability::Experimental, 'Permission-aware work-first dashboard approvals data provider.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-work-data-provider', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardWorkDataProvider', ExtensionSurfaceStability::Experimental, 'Permission-aware work-first dashboard work data provider.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-visitors-provider', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardVisitorsProvider', ExtensionSurfaceStability::Experimental, 'Permission-aware work-first dashboard visitors provider.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-page-ranking-provider', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardPageRankingProvider', ExtensionSurfaceStability::Experimental, 'Permission-aware work-first dashboard page ranking provider.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-page-language-matcher', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardPageLanguageMatcher', ExtensionSurfaceStability::Experimental, 'Effective language matching for already authorised dashboard pages, including optional workflow inheritance.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-attention-contributor', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardAttentionContributor', ExtensionSurfaceStability::Experimental, 'Permission-aware work-first dashboard attention contributor.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-attention-recovery-contributor', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardAttentionRecoveryContributor', ExtensionSurfaceStability::Experimental, 'Explicit verification of resolved dashboard attention issues.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-publishing-contributor', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardPublishingContributor', ExtensionSurfaceStability::Experimental, 'Permission-aware work-first dashboard publishing contributor.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.first-run-task-contributor', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\FirstRunTaskContributor', ExtensionSurfaceStability::Experimental, 'Adds permission-aware tasks to the dashboard getting-started checklist.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-alert-contributor', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardAlertContributor', ExtensionSurfaceStability::Experimental, 'Adds permission-aware status cards, or signals on an existing card, to the dashboard status strip.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-audience-widget', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardAudienceWidget', ExtensionSurfaceStability::Experimental, 'Shows audience widgets only for authorised scopes with recorded traffic.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-publishing-horizon-contributor', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardPublishingHorizonContributor', ExtensionSurfaceStability::Experimental, 'Adds authorised upcoming publications for a requested planning horizon.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-kpi-contributor', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardKpiContributor', ExtensionSurfaceStability::Experimental, 'Adds permission-aware headline figures with a period comparison to the dashboard KPI row.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-content-count-contributor', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardContentCountContributor', ExtensionSurfaceStability::Experimental, 'Adds a permission-aware count tile that links to its list in the dashboard content status row.', owner: 'capell-app/admin'),
            $this->entry('admin.contract.dashboard-activity-contributor', 'contract', 'Capell\\Admin\\Contracts\\Dashboard\\DashboardActivityContributor', ExtensionSurfaceStability::Experimental, 'Permission-aware work-first dashboard activity contributor.', owner: 'capell-app/admin'),
            $this->entry('core.action.publication-blocking-checks', 'action', 'Capell\\Core\\Actions\\Publishing\\GetPublicationBlockingChecksAction', ExtensionSurfaceStability::Experimental, 'Read-only publication blockers across authored page languages.'),
            $this->entry('admin.registrar.workspace', 'registrar', 'Capell\\Admin\\Support\\Bridges\\AdminBridgeRegistrar', ExtensionSurfaceStability::Stable, 'Registers permission-filtered role workspace tools from an Admin bridge.', 'admin.bridge-registrar-workspace', owner: 'capell-app/admin'),
            $this->entry('admin.render-hook.navigation-after', 'render-hook', 'panels::sidebar.nav.end', ExtensionSurfaceStability::Experimental, 'Admin navigation contribution hook.', owner: 'capell-app/admin'),
            $this->entry('admin.registry.surface-contribution', 'registry', 'Capell\\Admin\\Support\\AdminSurfaceContributionRegistry', ExtensionSurfaceStability::Experimental, 'Owner-aware ordered Admin surface contributions.', owner: 'capell-app/admin'),
            $this->entry('admin.tag.admin-tool-item', 'tagged-service', 'capell-admin:admin-tool-items', ExtensionSurfaceStability::Experimental, 'Container tag for admin header tool contributions.', owner: 'capell-app/admin'),
            $this->entry('admin.tag.header-menu-item', 'tagged-service', 'capell-admin:header-menu-items', ExtensionSurfaceStability::Experimental, 'Container tag for admin header Tools menu entries.', owner: 'capell-app/admin'),
            $this->entry('marketplace.contract.composer-change-publisher', 'contract', 'Capell\\Marketplace\\Contracts\\MarketplaceComposerChangePublisher', ExtensionSurfaceStability::Experimental, 'Typed optional Composer change publication boundary.', owner: 'capell-app/marketplace'),
            $this->entry('marketplace.contract.composer-requirement-remover', 'contract', 'Capell\\Marketplace\\Contracts\\MarketplaceComposerRequirementRemover', ExtensionSurfaceStability::Experimental, "Optional publisher companion that drops an uninstalled extension's requirement from the deployment source.", owner: 'capell-app/marketplace'),
            $this->entry('marketplace.contract.composer-removal-authorizer', 'contract', 'Capell\\Marketplace\\Contracts\\MarketplaceComposerRemovalAuthorizer', ExtensionSurfaceStability::Experimental, 'Authorises deployment requirement removal at enqueue time and revalidates approval after uninstall.', owner: 'capell-app/marketplace'),
            $this->entry('marketplace.dto.composer-removal-request', 'dto', 'Capell\\Marketplace\\Data\\MarketplaceComposerRemovalRequestData', ExtensionSurfaceStability::Experimental, 'Typed Composer requirement removal request data.', owner: 'capell-app/marketplace'),
            $this->entry('marketplace.dto.composer-publication-request', 'dto', 'Capell\\Marketplace\\Data\\MarketplaceComposerPublicationRequestData', ExtensionSurfaceStability::Experimental, 'Typed Composer publication request data.', owner: 'capell-app/marketplace'),
            $this->entry('marketplace.dto.composer-publication-result', 'dto', 'Capell\\Marketplace\\Data\\MarketplaceComposerPublicationResultData', ExtensionSurfaceStability::Experimental, 'Typed Composer publication result data.', owner: 'capell-app/marketplace'),
            $this->entry('marketplace.tag.composer-change-publisher', 'tagged-service', 'capell.marketplace.composer-change-publisher', ExtensionSurfaceStability::Experimental, 'Container tag for optional Composer change publishers.', owner: 'capell-app/marketplace'),
            $this->entry(
                'core.testing.extension-harness',
                'testing',
                ExtensionTestHarness::class,
                ExtensionSurfaceStability::Stable,
                'Manifest assertions plus real provider-bucket and receipt conformance checks.',
                'core.extension-test-harness',
                contractTestReferences: [
                    'https://github.com/capell-app/capell/blob/b052f23730ac6dcd3bf6a7470a4e95c12f06b443/tests/Feature/ExtensionConformanceTest.php#L24',
                    'https://github.com/capell-app/capell/blob/b052f23730ac6dcd3bf6a7470a4e95c12f06b443/tests/Feature/ExtensionConformanceFailureTest.php#L26',
                ],
            ),
            $this->entry('core.provider.package-service-provider', 'provider', AbstractPackageServiceProvider::class, ExtensionSurfaceStability::Stable, 'Package provider base class and its bootPackage, bootInstalledRuntime and bootInstalledPackage hooks.', 'core.package-service-provider'),
            $this->entry('core.contract.package-lifecycle-action', 'contract', PackageLifecycleAction::class, ExtensionSurfaceStability::Stable, 'Install, setup and uninstall lifecycle Action boundary.', 'core.package-lifecycle-action'),
            $this->entry('core.registry.settings-schema', 'registry', SettingsSchemaRegistry::class, ExtensionSurfaceStability::Stable, 'Registers package settings classes for the admin settings screens.', 'core.settings-schema-registry'),
            $this->entry('core.contract.extension-setting', 'contract', RegistersExtensionSetting::class, ExtensionSurfaceStability::Stable, 'Manifest settings contribution boundary.', 'core.extension-setting'),
            $this->entry('core.contract.extension-content-widget', 'contract', RegistersExtensionContentWidget::class, ExtensionSurfaceStability::Stable, 'Manifest content widget contribution boundary.', 'core.extension-content-widget'),
            $this->entry('frontend.registry.cache-invalidation', 'registry', 'Capell\\Frontend\\Support\\Cache\\CacheInvalidationRegistry', ExtensionSurfaceStability::Stable, 'Registers the cache invalidation rules a package declares.', 'frontend.cache-invalidation-registry', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.cache-invalidation-rule', 'dto', 'Capell\\Frontend\\Data\\CacheInvalidationRule', ExtensionSurfaceStability::Stable, 'Typed cache invalidation rule a package registers.', 'frontend.cache-invalidation-registry', owner: 'capell-app/frontend'),
            $this->entry('frontend.service.cache-invalidation-executor', 'service', 'Capell\\Frontend\\Support\\Cache\\CacheInvalidationExecutor', ExtensionSurfaceStability::Stable, 'Runs registered cache invalidation rules for a changed model or event.', 'frontend.cache-invalidation-executor', owner: 'capell-app/frontend'),
            $this->entry('core.schema.project-build-manifest-v1', 'schema', ProjectBuildManifestSchema::class, ExtensionSurfaceStability::Experimental, 'Closed JSON Schema for portable project build manifests.'),
            $this->entry('core.internal.registry-builder', 'internal', BuildExtensionContractRegistryAction::class, ExtensionSurfaceStability::Internal, 'Internal executable contribution index.'),
            $this->entry('core.internal.project-build-manifest-migration', 'internal', ProjectBuildManifestMigration::class, ExtensionSurfaceStability::Internal, 'Core-owned portable manifest migration boundary.'),
            $this->entry('frontend.contract.application-navigation-resolver', 'contract', 'Capell\\Frontend\\Contracts\\ApplicationNavigationResolver', ExtensionSurfaceStability::Experimental, 'Hydrated navigation shown around an application area.', owner: 'capell-app/frontend'),
            $this->entry('frontend.registry.application-area', 'registry', 'Capell\\Frontend\\Support\\Application\\ApplicationAreaRegistry', ExtensionSurfaceStability::Experimental, 'Host application areas rendered inside the theme.', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.application-area', 'dto', 'Capell\\Frontend\\Data\\ApplicationAreaData', ExtensionSurfaceStability::Experimental, 'An application area key and its shell page type.', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.application-page', 'dto', 'Capell\\Frontend\\Data\\ApplicationPageData', ExtensionSurfaceStability::Experimental, 'Hydrated render data for a host route rendered inside the theme.', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.application-navigation-item', 'dto', 'Capell\\Frontend\\Data\\ApplicationNavigationItemData', ExtensionSurfaceStability::Experimental, 'One hydrated application navigation link.', owner: 'capell-app/frontend'),
            $this->entry('frontend.middleware.application-page-context', 'middleware', 'frontend.application', ExtensionSurfaceStability::Experimental, 'Route middleware that renders a host route inside the theme, privately.', owner: 'capell-app/frontend'),
            $this->entry('frontend.contract.component-contributor', 'contract', 'Capell\\Frontend\\Contracts\\FrontendComponentContributor', ExtensionSurfaceStability::Experimental, 'Typed frontend component contribution boundary.', owner: 'capell-app/frontend'),
            $this->entry('frontend.contract.public-render-data-contributor', 'contract', 'Capell\\Frontend\\Contracts\\PublicRenderDataContributor', ExtensionSurfaceStability::Experimental, 'Typed public render-data contribution boundary.', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.public-render-data-contribution', 'dto', 'Capell\\Frontend\\Data\\PublicRenderDataContributionData', ExtensionSurfaceStability::Experimental, 'Validated public render-data value.', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.public-render-data-contribution-metadata', 'dto', 'Capell\\Frontend\\Data\\PublicRenderDataContributionMetadataData', ExtensionSurfaceStability::Experimental, 'Cheap public render-data fingerprint and dependency metadata.', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.public-render-data-cache-dependency', 'dto', 'Capell\\Frontend\\Data\\PublicRenderDataCacheDependencyData', ExtensionSurfaceStability::Experimental, 'Typed public render-data model dependency.', owner: 'capell-app/frontend'),
            $this->entry('frontend.registry.public-render-data-contributor', 'registry', 'Capell\\Frontend\\Support\\Render\\PublicRenderDataContributorRegistry', ExtensionSurfaceStability::Experimental, 'Deterministic public render-data contributor composition.', owner: 'capell-app/frontend'),
            $this->entry('frontend.registry.public-render-data-cache-dependency', 'registry', 'Capell\\Frontend\\Support\\Cache\\PublicRenderDataCacheDependencyRegistry', ExtensionSurfaceStability::Experimental, 'Host-scoped public render-data cache dependency index.', owner: 'capell-app/frontend'),
            $this->entry('frontend.registry.render-hook', 'registry', 'Capell\\Frontend\\Support\\Render\\RenderHookRegistry', ExtensionSurfaceStability::Stable, 'Owner-aware ordered Frontend render hooks.', 'frontend.render-hook-registry', owner: 'capell-app/frontend'),
            $this->entry('frontend.tag.public-render-data-contributor', 'tagged-service', 'capell.frontend.public-render-data-contributor', ExtensionSurfaceStability::Experimental, 'Container tag for public render-data contributors.', owner: 'capell-app/frontend'),
            $this->entry('frontend.contract.widget-resource-usage-contributor', 'contract', 'Capell\\Frontend\\Contracts\\FrontendWidgetResourceUsageContributor', ExtensionSurfaceStability::Experimental, 'Typed widget resource usage contribution boundary.', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.component-contribution', 'dto', 'Capell\\Frontend\\Data\\FrontendComponentContributionData', ExtensionSurfaceStability::Experimental, 'Named component contribution for a frontend runtime target.', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.package-dependency', 'dto', 'Capell\\Frontend\\Data\\Assets\\FrontendPackageDependencyData', ExtensionSurfaceStability::Experimental, 'Typed frontend package dependency declaration.', owner: 'capell-app/frontend'),
            $this->entry('frontend.dto.widget-resource-usage', 'dto', 'Capell\\Frontend\\Data\\Assets\\FrontendWidgetResourceUsageData', ExtensionSurfaceStability::Experimental, 'Typed widget resource usage data.', owner: 'capell-app/frontend'),
            $this->entry('frontend.enum.component-target', 'enum', 'Capell\\Frontend\\Enums\\FrontendComponentTarget', ExtensionSurfaceStability::Experimental, 'Supported frontend component runtime targets.', owner: 'capell-app/frontend'),
            $this->entry('frontend.enum.package-dependency-type', 'enum', 'Capell\\Frontend\\Enums\\FrontendPackageDependencyType', ExtensionSurfaceStability::Experimental, 'Supported frontend package dependency installation types.', owner: 'capell-app/frontend'),
            $this->entry('frontend.registry.package-dependency', 'registry', 'Capell\\Frontend\\Support\\Assets\\FrontendPackageDependencyRegistry', ExtensionSurfaceStability::Experimental, 'Registry for frontend package dependency declarations.', owner: 'capell-app/frontend'),
            $this->entry('frontend.tag.component-contributor', 'tagged-service', 'capell.frontend.component-contributor', ExtensionSurfaceStability::Experimental, 'Container tag for frontend component contributors.', owner: 'capell-app/frontend'),
            $this->entry('frontend.tag.widget-resource-usage-contributor', 'tagged-service', 'capell.frontend.widget-resource-usage-contributor', ExtensionSurfaceStability::Experimental, 'Container tag for widget resource usage contributors.', owner: 'capell-app/frontend'),
        ];
    }

    /** @param list<string> $contractTestReferences */
    private function entry(
        string $id,
        string $kind,
        string $identifier,
        ExtensionSurfaceStability $stability,
        string $summary,
        ?string $contractTestId = null,
        string $owner = 'capell-app/core',
        array $contractTestReferences = [],
    ): ExtensionSurfaceCatalogEntryData {
        return new ExtensionSurfaceCatalogEntryData(
            id: $id,
            kind: $kind,
            identifier: $identifier,
            ownerPackage: $owner,
            stability: $stability,
            introducedVersion: '1.0.0',
            summary: $summary,
            contractTestId: $contractTestId,
            contractTestReferences: $contractTestReferences,
        );
    }
}
