<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;

final class ConfigFilesCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.config.published';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Info;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $files = glob(config_path('capell*.php'));

        if ($files === false || $files === []) {
            return new DoctorCheckResultData((string) __('capell-core::doctor.config_files.label'), true, (string) __('capell-core::doctor.config_files.none'));
        }

        return new DoctorCheckResultData(
            label: (string) __('capell-core::doctor.config_files.label'),
            passed: true,
            message: (string) __('capell-core::doctor.config_files.found', ['files' => implode(', ', array_map(basename(...), $files))]),
            remediation: (string) __('capell-core::doctor.config_files.remediation'),
        );
    }
}
