<?php

declare(strict_types=1);

namespace Capell\Core\Jobs\Diagnostics;

use Capell\Core\Support\Diagnostics\QueueHeartbeat;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\ArgvInput;
use Throwable;

/**
 * Proves a worker is taking jobs from one queue by recording a timestamp
 * when it runs. Core's schedule dispatches it onto every monitored queue
 * every five minutes.
 *
 * It is unique per queue for ten minutes, so a stopped worker collects a few
 * of these jobs an hour rather than one per beat, and a lost job is replaced
 * well before the fifteen-minute staleness window ends.
 */
final class RecordQueueHeartbeatJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const int UNIQUE_FOR_SECONDS = 600;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public int $timeout = 30;

    public int $uniqueFor = self::UNIQUE_FOR_SECONDS;

    public function __construct(
        public readonly string $heartbeatConnection,
        public readonly string $heartbeatQueue,
    ) {
        $this->onConnection($heartbeatConnection);
        $this->onQueue($heartbeatQueue);
    }

    public function uniqueId(): string
    {
        return $this->heartbeatConnection . ':' . $this->heartbeatQueue;
    }

    public function handle(QueueHeartbeat $heartbeat, ?ArgvInput $input = null): void
    {
        $heartbeat->record($this->heartbeatConnection, $this->heartbeatQueue);

        $limit = QueueHeartbeat::workerMemoryLimit($input ?? new ArgvInput);

        if ($limit === null) {
            // A figure left by an earlier worker says nothing about this one, whose limit cannot be read.
            $heartbeat->forgetMemory($this->heartbeatConnection, $this->heartbeatQueue);

            return;
        }

        $heartbeat->recordMemory($this->heartbeatConnection, $this->heartbeatQueue, intdiv(memory_get_usage(true), 1024 * 1024), $limit);
    }

    /**
     * Nothing to undo. The next scheduled beat tries again, and a heartbeat
     * that stays stale is reported by the queue worker check.
     */
    public function failed(?Throwable $exception): void
    {
        Log::warning('A queue heartbeat was not recorded; the queue worker check will report the queue if this keeps happening.', [
            'connection' => $this->heartbeatConnection,
            'queue' => $this->heartbeatQueue,
            'exception' => $exception instanceof Throwable ? $exception::class . ': ' . $exception->getMessage() : null,
        ]);
    }
}
