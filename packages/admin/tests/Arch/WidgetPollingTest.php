<?php

declare(strict_types=1);

use Capell\Admin\Filament\Widgets\Dashboard\SiteStatsOverviewFilamentWidget;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\StatsOverviewWidget;

/**
 * Filament's stats and chart widgets poll every five seconds unless told otherwise.
 * Each poll is a full Livewire request, so one open dashboard kept the server busy
 * for as long as the tab stayed open. The guard asks each widget what
 * getPollingInterval() returns, so trait and settings-driven intervals count.
 *
 * @return list<class-string>
 */
function capellPollingWidgetClasses(): array
{
    $classes = [];

    foreach (glob(dirname(__DIR__, 3) . '/*/src', GLOB_ONLYDIR) ?: [] as $source) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo) {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());
            if (! str_ends_with($file->getPathname(), '.php')) {
                continue;
            }

            if (! str_contains($contents, 'StatsOverviewWidget') && ! str_contains($contents, 'ChartWidget')) {
                continue;
            }

            if (preg_match('/^namespace\s+([^;]+);/m', $contents, $namespace) !== 1) {
                continue;
            }

            if (preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $contents, $class) !== 1) {
                continue;
            }

            $name = $namespace[1] . '\\' . $class[1];

            if (! class_exists($name)) {
                continue;
            }

            $reflection = new ReflectionClass($name);
            if ($reflection->isAbstract()) {
                continue;
            }

            if (! $reflection->isSubclassOf(StatsOverviewWidget::class) && ! $reflection->isSubclassOf(ChartWidget::class)) {
                continue;
            }

            $classes[] = $name;
        }
    }

    sort($classes);

    return $classes;
}

function pollingIntervalSeconds(string $interval): float
{
    // Livewire's wire:poll reads whole numbers of ms, s or m only.
    if (preg_match('/^(\d+)(ms|s|m)?$/', trim($interval), $parts) !== 1) {
        throw new LogicException(sprintf('Cannot read the polling interval "%s".', $interval));
    }

    return (float) $parts[1] * match ($parts[2] ?? 's') {
        'ms' => 0.001,
        'm' => 60,
        default => 1,
    };
}

it('reads polling intervals in their own units', function (): void {
    expect(pollingIntervalSeconds('500ms'))->toBe(0.5)
        ->and(pollingIntervalSeconds('5s'))->toBe(5.0)
        ->and(pollingIntervalSeconds('2m'))->toBe(120.0)
        ->and(fn (): float => pollingIntervalSeconds('1h'))->toThrow(LogicException::class)
        ->and(fn (): float => pollingIntervalSeconds('90.5s'))->toThrow(LogicException::class);
});

it('finds the stats and chart widgets it guards', function (): void {
    expect(capellPollingWidgetClasses())->toContain(SiteStatsOverviewFilamentWidget::class);
});

it('keeps every Core stats and chart widget polling at most once a minute', function (): void {
    $tooOften = [];

    foreach (capellPollingWidgetClasses() as $class) {
        $widget = new ReflectionClass($class)->newInstanceWithoutConstructor();
        $interval = new ReflectionMethod($class, 'getPollingInterval')->invoke($widget);

        if (is_string($interval) && pollingIntervalSeconds($interval) < 60) {
            $tooOften[$class] = $interval;
        }
    }

    expect($tooOften)->toBe([]);
});
