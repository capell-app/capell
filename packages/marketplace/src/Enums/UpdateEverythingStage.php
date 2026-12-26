<?php

declare(strict_types=1);

namespace Capell\Marketplace\Enums;

/** The steps of one run, in the order they happen. */
enum UpdateEverythingStage: string
{
    case Close = 'close';
    case Copy = 'copy';
    case Composer = 'composer';
    case Start = 'start';
    case Upgrade = 'upgrade';
    case Check = 'check';
    case Open = 'open';

    public function next(): ?self
    {
        return self::cases()[$this->position() + 1] ?? null;
    }

    public function position(): int
    {
        return (int) array_search($this, self::cases(), true);
    }

    public function label(): string
    {
        return (string) __('capell-marketplace::update_everything.stages.' . $this->value);
    }
}
