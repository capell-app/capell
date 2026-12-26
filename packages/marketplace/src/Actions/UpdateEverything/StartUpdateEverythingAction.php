<?php

declare(strict_types=1);

namespace Capell\Marketplace\Actions\UpdateEverything;

use Capell\Marketplace\Data\UpdateEverythingRunData;
use Capell\Marketplace\Enums\UpdateEverythingCopy;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Capell\Marketplace\Jobs\UpdateEverythingJob;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingRight;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** The second click: the person has read the list and says yes. */
final class StartUpdateEverythingAction
{
    use AsFake;
    use AsObject;

    /** A list older than this is looked up again first. */
    public const int LIST_SECONDS = 1800;

    public function __construct(private readonly UpdateEverythingStore $store) {}

    /**
     * @param  string  $runId  The list the person read. Another one is not what they agreed to.
     * @return string|null The secret that lets this person into the closed site, or null when the list is gone or somebody has started it.
     */
    public function handle(Authenticatable $user, string $runId, bool $hasCopy = false): ?string
    {
        UpdateEverythingRight::assert($user);

        $run = $this->store->changing(function () use ($user, $runId, $hasCopy): ?UpdateEverythingRunData {
            $run = $this->store->read();

            if (! $run instanceof UpdateEverythingRunData
                || $run->id !== $runId
                || $run->status !== UpdateEverythingStatus::Ready
                || now()->getTimestamp() - (int) $run->updatedAt > self::LIST_SECONDS) {
                return null;
            }

            if ($run->copy === UpdateEverythingCopy::Person && ! $hasCopy) {
                throw ValidationException::withMessages([
                    'hasCopy' => (string) __('capell-marketplace::update_everything.copy_needed'),
                ]);
            }

            $run->status = UpdateEverythingStatus::Queued;
            $run->userId = $user->getAuthIdentifier();
            $run->secret = Str::random(40);
            $run->reason = null;

            $this->store->write($run);

            return $run;
        });

        if (! $run instanceof UpdateEverythingRunData) {
            return null;
        }

        UpdateEverythingJob::send($run->id);

        return $run->secret;
    }
}
