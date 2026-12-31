<?php

declare(strict_types=1);

namespace Capell\Core\Support\Health;

use Capell\Core\Contracts\Health\HealthCheck;
use Capell\Core\Data\Health\HealthCheckResultData;
use Capell\Core\Enums\Health\HealthSeverity;
use Capell\Core\Enums\Health\HealthStatus;
use Capell\Core\Support\Activity\ActivityMaintenanceLock;
use InvalidArgumentException;
use Override;

/**
 * Reports the activity maintenance lock held for longer than a night's rollup and prunes take.
 * A run that hangs keeps holding it, so every later rollup and prune waits and then gives up,
 * and the raw activity is neither counted nor removed until the run is stopped.
 */
final readonly class ActivityMaintenanceLockHealthCheck implements HealthCheck
{
    public function __construct(private ActivityMaintenanceLock $lock, private int $maximumHeldSeconds = 6 * 3600)
    {
        throw_if($maximumHeldSeconds < 1, InvalidArgumentException::class, 'The longest the activity maintenance lock may be held must be at least a second.');
    }

    #[Override]
    public function id(): string
    {
        return 'core.activity-maintenance-lock';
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
        $canTell = $this->lock->canTellWhetherHeld();
        $heldFor = $canTell ? $this->lock->heldForSeconds() : null;
        $stale = $heldFor !== null && $heldFor > $this->maximumHeldSeconds;
        // Where the database offers no lock, every rollup and prune refuses to start, so the raw
        // activity is never counted or removed: that is worth a warning too.
        $warn = $stale || ! $canTell;

        return new HealthCheckResultData(
            id: $this->id(),
            category: $this->category(),
            status: $warn ? HealthStatus::Warning : HealthStatus::Healthy,
            severity: $warn ? HealthSeverity::Warning : HealthSeverity::Info,
            summary: match (true) {
                ! $canTell => (string) __('capell-core::doctor.activity_lock.unknown'),
                $heldFor === null => (string) __('capell-core::doctor.activity_lock.idle'),
                $stale => (string) __('capell-core::doctor.activity_lock.stale', ['minutes' => intdiv($heldFor, 60), 'limit' => intdiv($this->maximumHeldSeconds, 60)]),
                default => (string) __('capell-core::doctor.activity_lock.running', ['minutes' => intdiv($heldFor, 60)]),
            },
            remediation: match (true) {
                ! $canTell => (string) __('capell-core::doctor.activity_lock.unknown_remediation'),
                $stale => (string) __('capell-core::doctor.activity_lock.stale_remediation'),
                default => null,
            },
            metrics: ['heldSeconds' => $heldFor, 'maximumHeldSeconds' => $this->maximumHeldSeconds],
        );
    }
}
