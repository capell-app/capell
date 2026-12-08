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
    private const string LABEL = 'Package cache matches the installed Composer packages';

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
                label: self::LABEL,
                passed: true,
                message: 'No Capell package cache has been built; outside production Capell discovers packages on each boot.',
                remediation: 'Run php artisan capell:package-cache during deployment.',
                severity: $this->severity(),
                evidence: $evidence,
            );
        }

        $passed = $state === PackageCacheState::Current;

        return new DoctorCheckResultData(
            label: self::LABEL,
            passed: $passed,
            message: $this->freshness->describe($state),
            remediation: $passed ? null : PackageCacheFreshness::REMEDIATION,
            severity: $this->severity(),
            evidence: $evidence,
        );
    }
}
