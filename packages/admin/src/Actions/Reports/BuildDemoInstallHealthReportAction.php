<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Reports;

use Capell\Admin\Contracts\Reports\BuildsReportSnapshot;
use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Data\Reports\ReportMetricData;
use Capell\Admin\Data\Reports\ReportSnapshotData;
use Capell\Admin\Enums\Reports\ReportFindingSeverity;
use Capell\Core\Actions\Diagnostics\BuildDoctorReportAction;
use Capell\Core\Actions\Diagnostics\ResolveCapellInstallationStateAction;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\Diagnostics\DoctorWarningSummaryData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\Diagnostics\CapellInstallationState;
use Capell\Core\Enums\Diagnostics\DoctorCheckOutcome;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Enums\SchemaProbeResult;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Diagnostics\Checks\InstallLifecycleCheck;
use Capell\Core\Support\Diagnostics\Checks\MigrationsCheck;
use Capell\Core\Support\Diagnostics\Checks\SlowPagesCheck;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Illuminate\Database\ConnectionResolverInterface;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildDemoInstallHealthReportAction implements BuildsReportSnapshot
{
    use AsFake;
    use AsObject;

    private const string REPORT_KEY = 'core.demo_install_health';

    public function __construct(
        private readonly RuntimeSchemaState $schemaState,
        private readonly ConnectionResolverInterface $connections,
    ) {}

    public function handle(): ReportSnapshotData
    {
        $installationState = ResolveCapellInstallationStateAction::run();

        if ($installationState === CapellInstallationState::NotInstalled) {
            return new ReportSnapshotData(
                key: self::REPORT_KEY,
                emptyState: __('capell-admin::reports.empty_state_demo_install_not_installed'),
                emptyDescription: __('capell-admin::reports.empty_checked_demo_install_not_installed'),
                emptyIcon: 'heroicon-o-information-circle',
                emptyIconColor: 'gray',
            );
        }

        if ($installationState === CapellInstallationState::Partial) {
            $findings = [];

            foreach ([resolve(MigrationsCheck::class), resolve(InstallLifecycleCheck::class)] as $check) {
                $finding = $this->findingForFailedCheck($check->check());

                if ($finding instanceof ReportFindingData) {
                    $findings[] = $finding;
                }
            }

            return new ReportSnapshotData(
                key: self::REPORT_KEY,
                emptyState: __('capell-admin::reports.empty_state_demo_install_health'),
                emptyDescription: __('capell-admin::reports.empty_checked_demo_install_health'),
                findings: $findings,
            );
        }

        $doctorFindings = [];
        // Slow pages have their own list in Site health, which follows the access of that screen.
        $doctorChecks = BuildDoctorReportAction::run(includePackageDoctors: false)->checks
            ->reject(static fn (DoctorCheckResultData $check): bool => $check->id === SlowPagesCheck::ID);

        foreach ($doctorChecks as $doctorCheck) {
            $finding = $this->findingForFailedCheck($doctorCheck);

            if ($finding instanceof ReportFindingData) {
                $doctorFindings[] = $finding;
            }
        }

        $demoFindings = [];
        $demoChecksPassed = 0;
        $demoChecksWithWarnings = 0;
        $demoChecks = [
            $this->queueConnectionCheck(),
            $this->cacheStoreCheck(),
            $this->storageLinkCheck(),
            $this->eventSourcingTablesCheck(),
            $this->settingsRowsCheck(),
        ];

        foreach ($demoChecks as $demoCheck) {
            $finding = $this->findingForFailedCheck($demoCheck);

            if ($finding instanceof ReportFindingData) {
                $demoFindings[] = $finding;
            } else {
                $demoChecksPassed++;
            }

            if ($demoCheck->isWarning()) {
                $demoChecksWithWarnings++;
            }
        }

        $checksPassed = $doctorChecks
            ->filter(fn (DoctorCheckResultData $doctorCheck): bool => $doctorCheck->outcome() === DoctorCheckOutcome::Passed)
            ->count() + $demoChecksPassed;
        $checksWithWarnings = $doctorChecks
            ->filter(fn (DoctorCheckResultData $doctorCheck): bool => $doctorCheck->isWarning())
            ->count() + $demoChecksWithWarnings;
        $checksTotal = $doctorChecks->count() + count($demoChecks);

        return new ReportSnapshotData(
            key: self::REPORT_KEY,
            emptyState: __('capell-admin::reports.empty_state_demo_install_health'),
            emptyDescription: __('capell-admin::reports.empty_checked_demo_install_health'),
            metrics: [
                new ReportMetricData(
                    label: __('capell-admin::reports.demo_install_health_metric_sites'),
                    value: SiteAccess::current()->query(Site::class)->count(),
                    description: __('capell-admin::reports.demo_install_health_metric_sites_description'),
                ),
                new ReportMetricData(
                    label: __('capell-admin::reports.demo_install_health_metric_languages'),
                    value: Language::query()->count(),
                    description: __('capell-admin::reports.demo_install_health_metric_languages_description'),
                ),
                new ReportMetricData(
                    label: __('capell-admin::reports.demo_install_health_metric_pages'),
                    value: $this->visiblePageCount(),
                    description: __('capell-admin::reports.demo_install_health_metric_pages_description'),
                ),
                new ReportMetricData(
                    label: __('capell-admin::reports.demo_install_health_metric_installed_packages'),
                    value: $this->installedPackagesCount(),
                    description: __('capell-admin::reports.demo_install_health_metric_installed_packages_description'),
                ),
                new ReportMetricData(
                    label: __('capell-admin::reports.demo_install_health_metric_settings_rows'),
                    value: $this->settingsRowsCount(),
                    description: __('capell-admin::reports.demo_install_health_metric_settings_rows_description'),
                ),
                new ReportMetricData(
                    label: __('capell-admin::reports.demo_install_health_metric_checks_passed'),
                    value: sprintf('%d / %d', $checksPassed, $checksTotal),
                    description: __('capell-admin::reports.demo_install_health_metric_checks_passed_description'),
                ),
                new ReportMetricData(
                    label: __('capell-admin::reports.demo_install_health_metric_checks_with_warnings'),
                    value: $checksWithWarnings,
                    description: __('capell-admin::reports.demo_install_health_metric_checks_with_warnings_description', [
                        'command' => DoctorWarningSummaryData::LIST_COMMAND,
                    ]),
                ),
            ],
            findings: array_merge($doctorFindings, $demoFindings),
        );
    }

    private function findingForFailedCheck(DoctorCheckResultData $check): ?ReportFindingData
    {
        $outcome = $check->outcome();

        if ($outcome === DoctorCheckOutcome::Passed) {
            return null;
        }

        $description = $check->message;

        if ($check->remediation !== null && $check->remediation !== '') {
            $description .= ' ' . __('capell-admin::reports.demo_install_health_finding_remediation', [
                'remediation' => $check->remediation,
            ]);
        }

        return new ReportFindingData(
            // The outcome, not the declared severity, says whether the problem
            // blocks the install: a warning stays a warning in the report.
            severity: match (true) {
                $outcome === DoctorCheckOutcome::Failed => ReportFindingSeverity::Critical,
                $check->severity === DoctorCheckSeverity::Info => ReportFindingSeverity::Info,
                default => ReportFindingSeverity::Warning,
            },
            title: $check->label,
            description: $description,
            id: $check->id,
            remediation: $check->remediation,
            evidence: $check->evidence,
        );
    }

    private function storageLinkCheck(): DoctorCheckResultData
    {
        $storagePath = public_path('storage');

        if (is_link($storagePath) || is_dir($storagePath)) {
            return new DoctorCheckResultData(
                label: __('capell-admin::reports.demo_install_health_check_storage_link'),
                passed: true,
                message: __('capell-admin::reports.demo_install_health_storage_link_present'),
                id: 'admin.storage-link',
                severity: DoctorCheckSeverity::Warning,
            );
        }

        return new DoctorCheckResultData(
            label: __('capell-admin::reports.demo_install_health_check_storage_link'),
            passed: false,
            message: __('capell-admin::reports.demo_install_health_storage_link_missing'),
            remediation: __('capell-admin::reports.demo_install_health_storage_link_remediation'),
            id: 'admin.storage-link',
            severity: DoctorCheckSeverity::Warning,
        );
    }

    private function queueConnectionCheck(): DoctorCheckResultData
    {
        $connection = config('queue.default');
        $driver = is_string($connection) ? config(sprintf('queue.connections.%s.driver', $connection)) : null;
        $passed = is_string($connection) && $connection !== '' && is_string($driver) && $driver !== '';

        return new DoctorCheckResultData(
            label: __('capell-admin::reports.demo_install_health_queue_label'),
            passed: $passed,
            message: $passed
                ? __('capell-admin::reports.demo_install_health_queue_passed', ['connection' => $connection, 'driver' => $driver])
                : __('capell-admin::reports.demo_install_health_queue_failed'),
            remediation: $passed ? null : (string) __('capell-admin::reports.demo_install_health_queue_remediation'),
            id: 'core.queue.connection-configured',
            severity: DoctorCheckSeverity::Critical,
            evidence: [
                'connection' => $connection,
                'driver' => $driver,
            ],
        );
    }

    private function cacheStoreCheck(): DoctorCheckResultData
    {
        $store = config('cache.default');
        $driver = is_string($store) ? config(sprintf('cache.stores.%s.driver', $store)) : null;
        $passed = is_string($store) && $store !== '' && is_string($driver) && $driver !== '';

        return new DoctorCheckResultData(
            label: __('capell-admin::reports.demo_install_health_cache_label'),
            passed: $passed,
            message: $passed
                ? __('capell-admin::reports.demo_install_health_cache_passed', ['store' => $store, 'driver' => $driver])
                : __('capell-admin::reports.demo_install_health_cache_failed'),
            remediation: $passed ? null : (string) __('capell-admin::reports.demo_install_health_cache_remediation'),
            id: 'core.cache.store-configured',
            severity: DoctorCheckSeverity::Critical,
            evidence: [
                'store' => $store,
                'driver' => $driver,
            ],
        );
    }

    private function eventSourcingTablesCheck(): DoctorCheckResultData
    {
        $tableResults = collect([(string) config('capell.database.external_tables.stored_events', 'stored_events'), TableName::resolve('page_revisions')])
            ->mapWithKeys(fn (string $table): array => [$table => $this->schemaState->tableResult($table)]);
        $unverifiableTables = $tableResults
            ->filter(fn (SchemaProbeResult $result): bool => $result === SchemaProbeResult::Failed)
            ->keys()
            ->all();

        if ($unverifiableTables !== []) {
            return new DoctorCheckResultData(
                label: __('capell-admin::reports.demo_install_health_check_event_sourcing'),
                passed: false,
                message: trans_choice('capell-admin::reports.demo_install_health_event_sourcing_unverifiable', count($unverifiableTables), [
                    'tables' => implode(', ', $unverifiableTables),
                ]),
                remediation: __('capell-admin::reports.demo_install_health_schema_probe_remediation'),
                id: 'core.schema.event-sourcing',
                severity: DoctorCheckSeverity::Warning,
                evidence: ['unverifiable_tables' => $unverifiableTables],
            );
        }

        $missingTables = $tableResults
            ->filter(fn (SchemaProbeResult $result): bool => $result === SchemaProbeResult::Absent)
            ->keys()
            ->all();

        if ($missingTables !== []) {
            return new DoctorCheckResultData(
                label: __('capell-admin::reports.demo_install_health_check_event_sourcing'),
                passed: false,
                message: trans_choice('capell-admin::reports.demo_install_health_event_sourcing_missing', count($missingTables), [
                    'tables' => implode(', ', $missingTables),
                ]),
                remediation: __('capell-admin::reports.demo_install_health_event_sourcing_remediation'),
                id: 'core.schema.event-sourcing',
                severity: DoctorCheckSeverity::Critical,
                evidence: ['missing_tables' => $missingTables],
            );
        }

        return new DoctorCheckResultData(
            label: __('capell-admin::reports.demo_install_health_check_event_sourcing'),
            passed: true,
            message: __('capell-admin::reports.demo_install_health_event_sourcing_present'),
            id: 'core.schema.event-sourcing',
            severity: DoctorCheckSeverity::Critical,
        );
    }

    private function settingsRowsCheck(): DoctorCheckResultData
    {
        $settingsRowsCount = $this->settingsRowsCount();

        if ($settingsRowsCount === 'Unavailable') {
            return new DoctorCheckResultData(
                label: __('capell-admin::reports.demo_install_health_check_settings_rows'),
                passed: false,
                message: __('capell-admin::reports.demo_install_health_settings_rows_unverifiable'),
                remediation: __('capell-admin::reports.demo_install_health_schema_probe_remediation'),
                id: 'admin.settings.rows',
                severity: DoctorCheckSeverity::Warning,
                evidence: ['table' => 'settings', 'schema_probe' => SchemaProbeResult::Failed->value],
            );
        }

        if ($settingsRowsCount > 0) {
            return new DoctorCheckResultData(
                label: __('capell-admin::reports.demo_install_health_check_settings_rows'),
                passed: true,
                message: __('capell-admin::reports.demo_install_health_settings_rows_present'),
                id: 'admin.settings.rows',
                severity: DoctorCheckSeverity::Warning,
            );
        }

        return new DoctorCheckResultData(
            label: __('capell-admin::reports.demo_install_health_check_settings_rows'),
            passed: false,
            message: __('capell-admin::reports.demo_install_health_settings_rows_missing'),
            remediation: __('capell-admin::reports.demo_install_health_settings_rows_remediation'),
            id: 'admin.settings.rows',
            severity: DoctorCheckSeverity::Warning,
        );
    }

    private function settingsRowsCount(): int|string
    {
        $tableResult = $this->schemaState->tableResult((string) (config('settings.repositories.database.table') ?: 'settings'));

        if ($tableResult === SchemaProbeResult::Failed) {
            return 'Unavailable';
        }

        if ($tableResult === SchemaProbeResult::Absent) {
            return 0;
        }

        return $this->connections->connection()->table((string) (config('settings.repositories.database.table') ?: 'settings'))->count();
    }

    private function visiblePageCount(): int|string
    {
        $tableResult = $this->schemaState->tableResult(TableName::resolve('pages'));

        if ($tableResult === SchemaProbeResult::Failed) {
            return 'Unavailable';
        }

        if ($tableResult === SchemaProbeResult::Absent) {
            return 0;
        }

        // Every page row the actor's sites own, including soft-deleted rows,
        // matching the raw table count a global actor has always seen.
        return SiteAccess::current()->scope(SiteAccess::current()->query(Page::class)->withoutGlobalScopes())->count();
    }

    private function installedPackagesCount(): int
    {
        return CapellCore::getPackages(withoutCore: false)
            ->filter(fn (PackageData $package): bool => $package->isInstalled())
            ->count();
    }
}
