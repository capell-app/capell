<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Enums\PackageCacheState;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Illuminate\Contracts\Foundation\Application;
use Override;

/**
 * Production boots from the package cache and never rediscovers, so a cache that no
 * longer matches the installed Composer packages hides new packages or breaks every
 * request after a removal. Outside production the boot rediscovers when Composer
 * changed, so the same finding is only a warning there.
 */
final class PackageCacheFreshnessCheck extends AbstractDoctorCheck
{
    public function __construct(
        private readonly Application $application,
        private readonly PackageCacheFreshness $freshness,
    ) {}

    protected function id(): string
    {
        return 'core.packages.cache-fresh';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Critical;
    }

    #[Override]
    protected function severityFor(DoctorCheckResultData $result): DoctorCheckSeverity
    {
        return $result->passed || $this->application->environment('production')
            ? DoctorCheckSeverity::Critical
            : DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $state = $this->freshness->state();
        $production = $this->application->environment('production');
        $evidence = ['state' => $state->value, 'rebuild_failure' => $this->freshness->rebuildFailure()];

        if ($state === PackageCacheState::Missing && ! $production) {
            return new DoctorCheckResultData(
                label: (string) __('capell-core::doctor.package_cache.label'),
                passed: true,
                message: (string) __('capell-core::doctor.package_cache.not_built'),
                remediation: (string) __('capell-core::doctor.package_cache.build'),
                severity: $this->severity(),
                evidence: $evidence,
            );
        }

        $passed = $state === PackageCacheState::Current;

        return new DoctorCheckResultData(
            label: (string) __('capell-core::doctor.package_cache.label'),
            passed: $passed,
            message: $this->freshness->describe($state),
            remediation: $passed ? null : (string) __('capell-core::doctor.package_cache.remediation'),
            severity: $this->severity(),
            evidence: $evidence,
        );
    }
}
