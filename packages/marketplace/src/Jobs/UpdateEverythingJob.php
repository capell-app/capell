<?php

declare(strict_types=1);

namespace Capell\Marketplace\Jobs;

use Capell\Marketplace\Actions\UpdateEverything\RunUpdateEverythingAction;
use Capell\Marketplace\Support\MarketplaceQueueWorkerCommand;
use Capell\Marketplace\Support\MarketplaceWorkerHeartbeat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One turn of a worker at Update everything: the look, or the update itself.
 *
 * It carries only the number of the run. What is done and what comes next is in the stored run, so a job that comes
 * twice finds the first one at work, or nothing left to do.
 */
final class UpdateEverythingJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Coming again does no harm: a run in good hands is left alone, a stopped one goes on at its step. */
    public int $tries = 3;

    public int $backoff = 60;

    /** Longer than every step together. Being stopped in the middle is worse than being slow. */
    public int $timeout = 7200;

    public function __construct(public readonly string $runId) {}

    public static function send(string $runId): void
    {
        dispatch(new self($runId))
            ->onConnection(MarketplaceQueueWorkerCommand::connectionName())
            ->onQueue(MarketplaceQueueWorkerCommand::queueName());
    }

    public function handle(): void
    {
        MarketplaceWorkerHeartbeat::record();

        RunUpdateEverythingAction::run($this->runId);
    }

    /** The run stays as it is: the scheduler takes it up. This is the trace for whoever looks after the server. */
    public function failed(?Throwable $throwable): void
    {
        Log::error('Update everything: the queue gave up on this run.', [
            'run' => $this->runId,
            'exception' => $throwable,
        ]);
    }
}
