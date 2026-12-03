<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Dashboard;

use Spatie\LaravelData\Data;

/** A headline figure with its change against the comparison period and a daily sparkline. */
final class DashboardKpiData extends Data
{
    /** @param list<int|float> $sparkline Oldest first; one point per day of the current period. */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $value,
        public readonly int|float $current,
        public readonly int|float|null $previous,
        public readonly string $comparisonLabel,
        public readonly array $sparkline = [],
        public readonly bool $higherIsBetter = true,
        public readonly int $sort = 100,
        public readonly ?string $url = null,
    ) {}

    /** Whole-percent change on the comparison period; null when there is nothing to compare with. */
    public function changePercent(): ?int
    {
        if ($this->previous === null || (float) $this->previous === 0.0) {
            return null;
        }

        return (int) round((($this->current - $this->previous) / abs($this->previous)) * 100);
    }

    /** 'good', 'bad' or 'flat', for colouring the trend line. */
    public function trendTone(): string
    {
        $change = $this->changePercent();
        if ($change === null || $change === 0) {
            return 'flat';
        }

        return ($change > 0) === $this->higherIsBetter ? 'good' : 'bad';
    }

    /** SVG polyline points in a 100 x 24 box, or null with fewer than two points. */
    public function sparklinePoints(): ?string
    {
        $count = count($this->sparkline);
        if ($count < 2) {
            return null;
        }

        $max = max($this->sparkline);
        $min = min($this->sparkline);
        $range = $max - $min;
        $points = [];
        foreach (array_values($this->sparkline) as $index => $value) {
            $x = round($index / ($count - 1) * 100, 2);
            $y = round((float) $range === 0.0 ? 12 : 22 - (($value - $min) / $range) * 20, 2);
            $points[] = $x . ',' . $y;
        }

        return implode(' ', $points);
    }
}
