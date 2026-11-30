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

        return new HealthCheckResultData(
            id: $this->id(),
            category: $this->category(),
            status: $stale ? HealthStatus::Warning : HealthStatus::Healthy,
            severity: $stale ? HealthSeverity::Warning : HealthSeverity::Info,
            summary: match (true) {
                ! $canTell => 'Capell cannot tell whether an activity rollup or prune is running on this database, as it offers no lock to hold. Each one refuses to start here, so none should be running.',
                $heldFor === null => 'No activity rollup or prune is running.',
                $stale => sprintf("An activity rollup or prune has held the maintenance lock for %d minutes, longer than the %d minutes a night's work should take, so the others wait and then give up.", intdiv($heldFor, 60), intdiv($this->maximumHeldSeconds, 60)),
                default => sprintf('An activity rollup or prune has held the maintenance lock for %d minutes.', intdiv($heldFor, 60)),
            },
            remediation: $stale ? 'Find the capell:activity process that is still running and check whether it is making progress. Stopping it lets the lock go, and the next scheduled rollup counts what it did not.' : null,
            metrics: ['heldSeconds' => $heldFor, 'maximumHeldSeconds' => $this->maximumHeldSeconds],
        );
    }
}
