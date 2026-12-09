<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Filament\Widgets\ChartWidget;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\TableWidget;

/**
 * A lazy dashboard widget's loading box is about the height the widget renders at, so the panels below do not jump
 * when it arrives. Filament draws every loading box at 8rem, which a chart or a table then more than doubles.
 */
trait HasDashboardSkeleton
{
    public function getPlaceholderHeight(): string
    {
        return match (true) {
            $this instanceof StatsOverviewWidget => '10rem',
            $this instanceof ChartWidget => '24rem',
            $this instanceof TableWidget => '20rem',
            default => '12rem',
        };
    }
}
