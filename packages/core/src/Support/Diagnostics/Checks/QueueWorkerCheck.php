<?php

declare(strict_types=1);

namespace Capell\Core\Support\Diagnostics\Checks;

use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Support\Diagnostics\QueueHeartbeat;
use Capell\Core\Support\Diagnostics\SchedulerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Warns when no queue worker is taking jobs from a monitored queue.
 *
 * A stopped worker leaves publishing, cache refreshes and installs queued for
 * ever while pages keep rendering, so this is a warning: it must never block
 * a deploy. A queue's heartbeat only counts as stale while the scheduler's is
 * fresh, because the scheduler dispatches the heartbeat jobs and a stopped
 * scheduler is reported by the hosting platform check. On the database
 * driver, jobs that have waited too long are reported whatever the scheduler
 * is doing, and outside production too: a new application puts its jobs in the
 * database, and nothing in it starts a worker.
 */
final class QueueWorkerCheck extends AbstractDoctorCheck
{
    public const string STATE_HEALTHY = 'healthy';

    public const string STATE_NOT_CHECKED = 'not_checked';

    public const string STATE_SYNC = 'sync';

    public const string STATE_SCHEDULER_STOPPED = 'scheduler_stopped';

    public const string STATE_STOPPED = 'stopped';

    public const string STATE_SHORT_OF_MEMORY = 'short_of_memory';

    /** Laravel stops a worker at its limit after the job it is running, so a job needs this much room under it. */
    private const int ROOM_FOR_A_JOB_MB = 32;

    public function __construct(
        private readonly Application $application,
        private readonly SchedulerHeartbeat $schedulerHeartbeat,
        private readonly QueueHeartbeat $queueHeartbeat,
    ) {}

    protected function id(): string
    {
        return 'core.queue.worker';
    }

    protected function severity(): DoctorCheckSeverity
    {
        return DoctorCheckSeverity::Warning;
    }

    protected function run(bool $installSummary): DoctorCheckResultData
    {
        $label = $this->text(__('capell-core::health.queue_worker.label'));

        if ($installSummary) {
            return $this->passed($label, self::STATE_NOT_CHECKED, $this->text(__('capell-core::health.queue_worker.not_checked')));
        }

        $monitoredQueues = $this->queueHeartbeat->monitoredQueues();
        // A connection config/queue.php does not define (a typo in CAPELL_HEALTH_QUEUES) is named rather than checked.
        $unknown = array_values(array_map(
            static fn (array $monitored): string => QueueHeartbeat::displayName($monitored['connection'], $monitored['queue']),
            array_filter($monitoredQueues, static fn (array $monitored): bool => ! QueueHeartbeat::isConfigured($monitored['connection'])),
        ));
        $queues = array_values(array_filter(
            $monitoredQueues,
            static fn (array $monitored): bool => QueueHeartbeat::isConfigured($monitored['connection'])
                && QueueHeartbeat::driver($monitored['connection']) !== 'sync',
        ));

        if ($queues === [] && $unknown === []) {
            return $this->passed($label, self::STATE_SYNC, $this->text(__('capell-core::health.queue_worker.sync')));
        }

        $waiting = $this->waitingDatabaseJobs($queues);

        if (! $this->application->environment('production')) {
            return $waiting === []
                ? $this->passed($label, self::STATE_NOT_CHECKED, $this->text(__('capell-core::health.queue_worker.not_checked')))
                : new DoctorCheckResultData(
                    label: $label,
                    passed: false,
                    message: $this->waitingMessage($waiting),
                    remediation: $this->text(__('capell-core::health.queue_worker.waiting_remediation')),
                    severity: $this->severity(),
                    evidence: ['state' => self::STATE_STOPPED, 'waiting_jobs' => $waiting],
                );
        }

        $schedulerBeatAt = $this->schedulerHeartbeat->lastBeatAt();
        $schedulerRunning = $schedulerBeatAt instanceof CarbonImmutable && ! $this->schedulerHeartbeat->isStale($schedulerBeatAt);

        /** @var array<string, string|null> $staleQueues name => ISO time of the last beat, or null when none */
        $staleQueues = [];

        if ($schedulerRunning) {
            foreach ($queues as $monitored) {
                $beatAt = $this->queueHeartbeat->lastBeatAt($monitored['connection'], $monitored['queue']);
                // A queue that has never recorded a beat counts once its first heartbeat job is older than the window.
                $evidenceAt = $beatAt ?? $this->queueHeartbeat->firstDispatchedAt($monitored['connection'], $monitored['queue']);

                if ($evidenceAt instanceof CarbonImmutable && $this->queueHeartbeat->isStale($evidenceAt)) {
                    $staleQueues[QueueHeartbeat::displayName($monitored['connection'], $monitored['queue'])] = $beatAt?->toIso8601String();
                }
            }
        }

        $evidence = [
            'queues' => array_map(static fn (array $monitored): string => QueueHeartbeat::displayName($monitored['connection'], $monitored['queue']), $queues),
            'scheduler_heartbeat_at' => $schedulerBeatAt?->toIso8601String(),
            'stale_queues' => $staleQueues,
            'waiting_jobs' => $waiting,
            'unknown_connections' => $unknown,
        ];

        if ($staleQueues === [] && $waiting === [] && $unknown === []) {
            $short = $this->shortOfMemory($queues);

            if ($short !== []) {
                return new DoctorCheckResultData(
                    label: $label,
                    passed: false,
                    message: $this->text(__('capell-core::health.queue_worker.memory', ['queues' => implode(', ', $short)])),
                    remediation: $this->text(__('capell-core::health.queue_worker.memory_remediation')),
                    severity: $this->severity(),
                    evidence: ['state' => self::STATE_SHORT_OF_MEMORY, ...$evidence, 'short_of_memory' => $short],
                );
            }

            return $schedulerRunning
                ? $this->passed($label, self::STATE_HEALTHY, $this->text(__('capell-core::health.queue_worker.healthy', ['queues' => implode(', ', $evidence['queues'])])), $evidence)
                : $this->passed($label, self::STATE_SCHEDULER_STOPPED, $this->text(__('capell-core::health.queue_worker.scheduler_stopped')), $evidence);
        }

        $messages = [];

        if ($staleQueues !== []) {
            $messages[] = $this->text(__('capell-core::health.queue_worker.stale', ['queues' => implode(', ', array_keys($staleQueues))]));
        }

        if ($waiting !== []) {
            $messages[] = $this->waitingMessage($waiting);
        }

        if ($unknown !== []) {
            $messages[] = $this->text(__('capell-core::health.queue_worker.unknown_connection', ['queues' => implode(', ', $unknown)]));
        }

        return new DoctorCheckResultData(
            label: $label,
            passed: false,
            message: implode(' ', $messages),
            remediation: $this->text(__('capell-core::health.queue_worker.remediation')),
            severity: $this->severity(),
            evidence: ['state' => self::STATE_STOPPED, ...$evidence],
        );
    }

    /**
     * @param  list<array{connection: string, queue: string}>  $queues
     * @return list<string> each queue whose worker is close to its limit, with what it holds
     */
    private function shortOfMemory(array $queues): array
    {
        $short = [];

        foreach ($queues as $monitored) {
            $memory = $this->queueHeartbeat->memory($monitored['connection'], $monitored['queue']);

            if ($memory !== null && $memory['limit'] - $memory['used'] < self::ROOM_FOR_A_JOB_MB) {
                $short[] = sprintf('%s (%s)', QueueHeartbeat::displayName($monitored['connection'], $monitored['queue']), __('capell-core::health.measured.megabytes', ['used' => $memory['used'], 'limit' => $memory['limit']]));
            }
        }

        return $short;
    }

    /**
     * Unreserved jobs that became available more than the staleness window
     * ago, counted per monitored queue on database connections. A missing or
     * unreadable jobs table is reported by the queue jobs table checks.
     *
     * @param  list<array{connection: string, queue: string}>  $queues
     * @return array<string, int> queue name => waiting job count
     */
    private function waitingDatabaseJobs(array $queues): array
    {
        $waiting = [];
        $cutoff = CarbonImmutable::now()->subSeconds(QueueHeartbeat::STALE_AFTER_SECONDS)->getTimestamp();

        foreach ($queues as $monitored) {
            $connection = $monitored['connection'];

            if (QueueHeartbeat::driver($connection) !== 'database') {
                continue;
            }

            $table = config(sprintf('queue.connections.%s.table', $connection), 'jobs');
            $databaseConnection = config(sprintf('queue.connections.%s.connection', $connection));

            try {
                $count = DB::connection(is_string($databaseConnection) && $databaseConnection !== '' ? $databaseConnection : null)
                    ->table(is_string($table) && $table !== '' ? $table : 'jobs')
                    ->where('queue', $monitored['queue'])
                    ->whereNull('reserved_at')
                    ->where('available_at', '<=', $cutoff)
                    ->count();
            } catch (Throwable) {
                continue;
            }

            if ($count > 0) {
                $waiting[QueueHeartbeat::displayName($connection, $monitored['queue'])] = $count;
            }
        }

        return $waiting;
    }

    /** @param  array<string, int>  $waiting  queue name => waiting job count */
    private function waitingMessage(array $waiting): string
    {
        return $this->text(__('capell-core::health.queue_worker.waiting', [
            'queues' => implode(', ', array_map(
                static fn (string $queue, int $count): string => sprintf('%s (%d)', $queue, $count),
                array_keys($waiting),
                $waiting,
            )),
        ]));
    }

    /** @param  array<string, mixed>  $evidence */
    private function passed(string $label, string $state, string $message, array $evidence = []): DoctorCheckResultData
    {
        return new DoctorCheckResultData(
            label: $label,
            passed: true,
            message: $message,
            severity: $this->severity(),
            evidence: ['state' => $state, ...$evidence],
        );
    }

    private function text(mixed $line): string
    {
        return is_string($line) ? $line : '';
    }
}
