<?php

declare(strict_types=1);

namespace Capell\Core\Support\Health;

use Capell\Core\Contracts\Health\HealthCheck;
use Capell\Core\Data\Health\HealthCheckResultData;
use Capell\Core\Enums\Health\HealthSeverity;
use Capell\Core\Enums\Health\HealthStatus;
use Capell\Core\Enums\PackageCacheState;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Illuminate\Contracts\Foundation\Application;
use Override;

/**
 * Reports a package cache that no longer matches the installed Composer packages, so the
 * admin dashboard's health alert and `capell:health` show it. Critical in production, where
 * the cache is never rediscovered; a warning elsewhere, where the boot rediscovers.
 */
final readonly class PackageCacheHealthCheck implements HealthCheck
{
    public function __construct(private Application $application) {}

    #[Override]
    public function id(): string
    {
        return 'core.package-cache';
    }

    #[Override]
    public function category(): string
    {
        return 'operations';
    }

    #[Override]
    public function timeoutSeconds(): int
    {
        return 10;
    }

    #[Override]
    public function run(): HealthCheckResultData
    {
        $freshness = $this->application->make(PackageCacheFreshness::class);
        $state = $freshness->state();
        $production = $this->application->environment('production');
        $failed = $state->isOutOfDate() || ($state === PackageCacheState::Missing && $production);

        return new HealthCheckResultData(
            id: $this->id(),
            category: $this->category(),
            status: match (true) {
                ! $failed => HealthStatus::Healthy,
                $production => HealthStatus::Failed,
                default => HealthStatus::Warning,
            },
            severity: match (true) {
                ! $failed => HealthSeverity::Info,
                $production => HealthSeverity::Critical,
                default => HealthSeverity::Warning,
            },
            summary: $state === PackageCacheState::Missing && ! $production
                ? 'No Capell package cache has been built; outside production Capell discovers packages on each boot.'
                : $freshness->describe($state),
            remediation: $failed ? PackageCacheFreshness::REMEDIATION : null,
            metrics: ['current' => $state === PackageCacheState::Current, 'rebuildFailed' => $state === PackageCacheState::RebuildFailed],
        );
    }
}
