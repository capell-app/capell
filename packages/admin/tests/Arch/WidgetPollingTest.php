<?php

declare(strict_types=1);

use Capell\Admin\Filament\Widgets\Dashboard\SiteStatsOverviewFilamentWidget;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\StatsOverviewWidget;

/**
 * Filament's stats and chart widgets poll every five seconds unless told otherwise.
 * Each poll is a full Livewire request, so one open dashboard kept the server busy
 * for as long as the tab stayed open. Capell widgets must opt out explicitly.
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

it('finds the stats and chart widgets it guards', function (): void {
    expect(capellPollingWidgetClasses())->toContain(SiteStatsOverviewFilamentWidget::class);
});

it('keeps every stats and chart widget from polling the server', function (): void {
    $polling = array_values(array_filter(
        capellPollingWidgetClasses(),
        static fn (string $class): bool => new ReflectionClass($class)->getProperty('pollingInterval')->getDefaultValue() !== null,
    ));

    expect($polling)->toBe([]);
});
