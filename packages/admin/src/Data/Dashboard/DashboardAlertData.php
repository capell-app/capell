<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Dashboard;

use Capell\Admin\Enums\DashboardAlertStateEnum;
use Spatie\LaravelData\Data;

/**
 * A status card, or a contribution to one. Contributions sharing a key are merged:
 * the first title, caption, healthy message and URL win and the signals are combined.
 */
final class DashboardAlertData extends Data
{
    /** @param list<DashboardAlertSignalData> $signals */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly string $healthyMessage,
        public readonly array $signals,
        public readonly int $sort = 100,
        public readonly ?string $url = null,
        public readonly ?string $emptyMessage = null,
    ) {}

    public function state(): DashboardAlertStateEnum
    {
        if ($this->signals === []) {
            return DashboardAlertStateEnum::Unavailable;
        }

        $state = DashboardAlertStateEnum::Healthy;
        foreach ($this->signals as $signal) {
            $state = $state->worst($signal->state);
        }

        return $state;
    }

    /** The big number: everything on the card that needs someone. */
    public function value(): int
    {
        return array_sum(array_map(
            static fn (DashboardAlertSignalData $signal): int => $signal->state->needsAttention() ? $signal->count : 0,
            $this->signals,
        ));
    }

    /** One line: what needs attention, what is unknown, or the card's all-clear sentence. */
    public function explanation(): string
    {
        $flagged = array_values(array_filter($this->signals, static fn (DashboardAlertSignalData $signal): bool => $signal->state->needsAttention()));
        $unavailable = array_values(array_filter($this->signals, static fn (DashboardAlertSignalData $signal): bool => $signal->state === DashboardAlertStateEnum::Unavailable));
        if ($flagged !== []) {
            usort($flagged, static fn (DashboardAlertSignalData $left, DashboardAlertSignalData $right): int => $right->state->weight() <=> $left->state->weight());

            return implode(' · ', array_map(static fn (DashboardAlertSignalData $signal): string => $signal->label, [...$flagged, ...$unavailable]));
        }

        if ($this->signals === []) {
            return $this->emptyMessage ?? $this->healthyMessage;
        }

        return $unavailable === [] ? $this->healthyMessage : implode(' · ', array_map(static fn (DashboardAlertSignalData $signal): string => $signal->label, $unavailable));
    }

    public function merge(self $other): self
    {
        return new self(
            key: $this->key,
            title: $this->title,
            healthyMessage: $this->healthyMessage,
            signals: [...$this->signals, ...$other->signals],
            sort: min($this->sort, $other->sort),
            url: $this->url ?? $other->url,
            emptyMessage: $this->emptyMessage ?? $other->emptyMessage,
        );
    }
}
