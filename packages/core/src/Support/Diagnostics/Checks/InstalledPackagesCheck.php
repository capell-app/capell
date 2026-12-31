<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Facades\CapellCore;

final class InstalledPackagesCheck extends AbstractDoctorCheck
{
    protected function id(): string
    {
        return 'core.packages.installed';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $packages = CapellCore::getPackages(withoutCore: false)
            ->filter(fn (PackageData $package): bool => $package->isInstalled())
            ->keys();

        if ($packages->isEmpty()) {
            return new DoctorCheckResultData(
                label: (string) __('capell-core::doctor.installed_packages.label'),
                passed: false,
                message: (string) __('capell-core::doctor.installed_packages.none'),
                remediation: (string) __('capell-core::doctor.installed_packages.remediation'),
            );
        }

        return new DoctorCheckResultData((string) __('capell-core::doctor.installed_packages.label'), true, (string) __('capell-core::doctor.installed_packages.passed', ['count' => $packages->count()]));
    }
}
