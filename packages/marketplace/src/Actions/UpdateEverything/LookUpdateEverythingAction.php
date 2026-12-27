<?php

declare(strict_types=1);

namespace Capell\Marketplace\Actions\UpdateEverything;

use Capell\Marketplace\Data\UpdateEverythingRunData;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Capell\Marketplace\Jobs\UpdateEverythingJob;
use Capell\Marketplace\Support\UpdateEverything\DatabaseCopy;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingRight;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** The first click: ask a worker to find out what an update would change. Changes nothing on the site. */
final class LookUpdateEverythingAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly UpdateEverythingStore $store,
        private readonly DatabaseCopy $copy,
    ) {}

    /** False when a run is under way, or waits for somebody to finish it. */
    public function handle(Authenticatable $user): bool
    {
        UpdateEverythingRight::assert($user);

        abort_if(ListUpdateEverythingObstaclesAction::run() !== [], 409);

        $run = $this->store->changing(function () use ($user): ?UpdateEverythingRunData {
            $last = $this->store->read();

            if ($last instanceof UpdateEverythingRunData && ! ClearUpdateEverythingAction::mayClear($last, $this->store)) {
                return null;
            }

            $this->store->forget();

            $run = new UpdateEverythingRunData(
                id: (string) Str::uuid(),
                status: UpdateEverythingStatus::Looking,
                userId: $user->getAuthIdentifier(),
                copy: $this->copy->kind(),
            );
            $this->store->write($run);

            return $run;
        });

        if (! $run instanceof UpdateEverythingRunData) {
            return false;
        }

        UpdateEverythingJob::send($run->id);

        return true;
    }
}
