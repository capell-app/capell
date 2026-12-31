<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Support\Process\ProcessExecutionSupport;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Reports the external tooling Capell shells out to.
 *
 * Shared hosts commonly disable proc_open, and slim containers ship no Composer
 * or Node. Each of those removes a specific feature rather than breaking the
 * site, so this is a warning that names what stops working.
 */
final class RuntimeToolingCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.runtime.tooling';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $label = (string) __('capell-core::doctor.tooling.label');
        $missing = [];

        // Only an installation that installs extensions or builds assets on the
        // server actually needs this tooling. A deployment that runs Composer and
        // builds assets in CI ships a server with neither, which is correct and
        // must not fail the health gate that capell:install exits on.
        $serverSideTooling = config('capell.server_side_tooling', false) === true;
        $evidence = ['server_side_tooling' => $serverSideTooling];

        $processExecution = ProcessExecutionSupport::isAvailable();
        $evidence['proc_open'] = $processExecution;

        if (! $processExecution) {
            return new DoctorCheckResultData(
                $label,
                ! $serverSideTooling,
                (string) __('capell-core::doctor.tooling.no_processes'),
                (string) __('capell-core::doctor.tooling.no_processes_remediation'),
                severity: $this->severity(),
                evidence: $evidence,
            );
        }

        $finder = new ExecutableFinder;

        foreach ($this->requiredBinaries() as $binary => $consequence) {
            $path = $finder->find($binary);
            $evidence[$binary] = $path ?? false;

            if ($path === null) {
                $missing[] = sprintf('%s (%s)', $binary, $consequence);
            }
        }

        if ($missing === []) {
            return new DoctorCheckResultData($label, true, (string) __('capell-core::doctor.tooling.passed'), severity: $this->severity(), evidence: $evidence);
        }

        return new DoctorCheckResultData(
            $label,
            ! $serverSideTooling,
            $serverSideTooling
                ? (string) __('capell-core::doctor.tooling.missing', ['binaries' => implode('; ', $missing)])
                : (string) __('capell-core::doctor.tooling.missing_information', ['binaries' => implode('; ', $missing)]),
            (string) __('capell-core::doctor.tooling.missing_remediation'),
            severity: $this->severity(),
            evidence: $evidence,
        );
    }

    /**
     * @return array<string, string>
     */
    private function requiredBinaries(): array
    {
        return [
            'composer' => (string) __('capell-core::doctor.tooling.needed_for_composer'),
            'npm' => (string) __('capell-core::doctor.tooling.needed_for_npm'),
        ];
    }
}
