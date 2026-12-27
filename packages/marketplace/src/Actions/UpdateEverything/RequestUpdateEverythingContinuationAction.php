<?php

declare(strict_types=1);

namespace Capell\Marketplace\Actions\UpdateEverything;

use Capell\Marketplace\Data\UpdateEverythingRunData;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingRight;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Try the update again, from the newest versions on. Queue workers rest while a site is closed, so the scheduler does it, within a minute.
 */
final class RequestUpdateEverythingContinuationAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly UpdateEverythingStore $store) {}

    public function handle(Authenticatable $user): bool
    {
        UpdateEverythingRight::assert($user);

        return $this->store->changing(function (): bool {
            $run = $this->store->read();

            if (! $run instanceof UpdateEverythingRunData || $run->status !== UpdateEverythingStatus::Closed) {
                return false;
            }

            $run->continueRequested = true;
            $this->store->write($run);

            return true;
        }) === true;
    }
}
