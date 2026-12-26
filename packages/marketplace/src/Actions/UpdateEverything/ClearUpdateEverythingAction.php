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

/** Put away a list nobody wants, or the result of a run that has ended. */
final class ClearUpdateEverythingAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly UpdateEverythingStore $store) {}

    /** A run that may still change the site, or that left it closed, is never put away. */
    public static function mayClear(UpdateEverythingRunData $run, UpdateEverythingStore $store): bool
    {
        return match ($run->status) {
            UpdateEverythingStatus::Running => false,
            UpdateEverythingStatus::Closed => ! app()->isDownForMaintenance(),
            UpdateEverythingStatus::Looking, UpdateEverythingStatus::Queued => $store->hasStopped($run),
            default => true,
        };
    }

    public function handle(Authenticatable $user): bool
    {
        UpdateEverythingRight::assert($user);

        return $this->store->changing(function (): bool {
            $run = $this->store->read();

            if ($run instanceof UpdateEverythingRunData && ! self::mayClear($run, $this->store)) {
                return false;
            }

            $this->store->forget();

            return true;
        }) === true;
    }
}
