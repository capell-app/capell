<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/** How much a dashboard status card or signal needs someone, from fine to urgent. */
enum DashboardAlertStateEnum: string
{
    case Healthy = 'healthy';
    case Unavailable = 'unavailable';
    case Attention = 'attention';
    case Critical = 'critical';

    public function weight(): int
    {
        return match ($this) {
            self::Healthy => 0,
            self::Unavailable => 1,
            self::Attention => 2,
            self::Critical => 3,
        };
    }

    public function needsAttention(): bool
    {
        return $this === self::Attention || $this === self::Critical;
    }

    public function worst(self $other): self
    {
        return $other->weight() > $this->weight() ? $other : $this;
    }
}
