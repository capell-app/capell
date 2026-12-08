<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Diagnostics;

use Capell\Core\Jobs\Diagnostics\RecordQueueHeartbeatJob;
use Capell\Core\Support\Diagnostics\QueueHeartbeat;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Puts one heartbeat job on every monitored queue. A sync connection has no
 * worker to prove, so it is skipped, and so is a connection config/queue.php
 * does not define, which the queue worker check names instead. A queue that
 * refuses the job is reported and the others still get theirs.
 *
 * @method static int run()
 */
final class DispatchQueueHeartbeatsAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly QueueHeartbeat $heartbeat) {}

    /** @return int the number of queues a heartbeat was dispatched to */
    public function handle(): int
    {
        $dispatched = 0;

        foreach ($this->heartbeat->monitoredQueues() as $monitored) {
            if (! QueueHeartbeat::isConfigured($monitored['connection'])) {
                continue;
            }

            if (QueueHeartbeat::driver($monitored['connection']) === 'sync') {
                continue;
            }

            // Marked first: a queue that keeps refusing the job goes stale and is reported by the queue worker check.
            $this->heartbeat->markDispatched($monitored['connection'], $monitored['queue']);

            try {
                dispatch(new RecordQueueHeartbeatJob($monitored['connection'], $monitored['queue']));
            } catch (Throwable $throwable) {
                report($throwable);

                continue;
            }

            $dispatched++;
        }

        return $dispatched;
    }
}
