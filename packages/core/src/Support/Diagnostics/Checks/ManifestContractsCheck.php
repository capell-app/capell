<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Actions\Extensions\AuditExtensionContractsAction;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Override;

final class ManifestContractsCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.manifest-v3.valid';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Warning;
    }

    #[Override]
    protected function severityFor(DoctorCheckResultData $result): DoctorCheckSeverity
    {
        return ($result->evidence['error_count'] ?? 0) > 0
            ? DoctorCheckSeverity::Critical
            : DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        // Runtime deprecations have their own doctor check; counting them here too would report each one twice.
        $results = array_filter(
            AuditExtensionContractsAction::run(allowExportIgnoredScreenshots: true),
            static fn (array $result): bool => $result['manifest_path'] !== AuditExtensionContractsAction::RUNTIME_DEPRECATIONS,
        );
        $errors = array_filter($results, static fn (array $result): bool => $result['severity'] === 'error');

        if ($errors !== []) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.manifests.label'), false, (string) __('capell-core::doctor.manifests.errors', ['count' => count($errors)]), (string) __('capell-core::doctor.manifests.remediation'), evidence: ['error_count' => count($errors)]);
        }

        $warnings = array_filter($results, static fn (array $result): bool => $result['severity'] === 'warning');

        // Contract warnings compare what a package's manifest declares with what its providers
        // register in this process. They are for extension authors, and from a console process
        // they also report every admin-only or frontend-only contribution that has not booted.
        // The install summary leaves them out so a first install is not greeted by dozens of
        // warnings nobody can act on; `capell:doctor --warnings` still lists them, and errors
        // still fail the install either way.
        if ($warnings !== [] && ! $installSummary) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.manifests.label'), false, (string) __('capell-core::doctor.manifests.warnings', ['count' => count($warnings)]), (string) __('capell-core::doctor.manifests.remediation'), evidence: ['warning_count' => count($warnings)]);
        }

        return new DoctorCheckResultData((string) __('capell-core::doctor.manifests.label'), true, (string) __('capell-core::doctor.manifests.passed'));
    }
}
