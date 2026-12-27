<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support\UpdateEverything;

use Capell\Marketplace\Data\UpdateEverythingRunData;
use Capell\Marketplace\Enums\UpdateEverythingStage;

/** What the page shows while a run is under way. No secret, path or tool output is in it. */
final readonly class UpdateEverythingProgress
{
    public function __construct(private UpdateEverythingStore $store) {}

    /** @return array{active: bool, stopped: bool, steps: list<array{label: string, state: string}>} */
    public function describe(?UpdateEverythingRunData $run): array
    {
        return [
            'active' => $run?->status->isActive() ?? false,
            'stopped' => $run instanceof UpdateEverythingRunData && $this->store->hasStopped($run),
            'steps' => array_map(static fn (UpdateEverythingStage $stage): array => [
                'label' => $stage->label(),
                'state' => match (true) {
                    ! $run?->stage instanceof UpdateEverythingStage || $stage->position() > $run->stage->position() => 'waiting',
                    $stage === $run->stage => 'now',
                    default => 'done',
                },
            ], UpdateEverythingStage::cases()),
        ];
    }
}
