<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit\Widgets;

use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Filament\Resources\Resource;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Reactive;
use Override;

/**
 * The chart a resource declares through {@see DeclaresListKit}, above its list, as a bar
 * chart. It waits closed behind "Figures", so the list starts near the top, and is left out
 * while it has nothing to show. The data is cached for 60 seconds per site scope and locale.
 *
 * @phpstan-import-type ListKitChartData from ListKitChart
 */
final class ListKitChartWidget extends ChartWidget
{
    /** @var class-string<resource&DeclaresListKit>|null */
    #[Locked]
    public ?string $resource = null;

    /** The site the list is narrowed to. It only narrows further what this person may see. */
    #[Reactive]
    public ?int $chosenSiteId = null;

    protected static bool $isLazy = true;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'capell-admin::filament.list-kit.chart';

    /** @var ListKitChartData|null */
    private ?array $resolved = null;

    /** The declaration, read once per request: false when there is none. */
    private ListKitChart|false|null $declaration = null;

    #[Override]
    public static function canView(): bool
    {
        return ListKit::showsStatistics();
    }

    /** Whether any bar has a height: a chart of zeros only says that nothing has happened yet. */
    public function hasFigures(): bool
    {
        return array_any(
            $this->resolved()['series'],
            static fn (array $series): bool => array_any($series['data'], static fn (int|float $value): bool => (float) $value !== 0.0),
        );
    }

    #[Override]
    public function getHeading(): ?string
    {
        return $this->chart()?->getHeading();
    }

    #[Override]
    protected function getMaxHeight(): string
    {
        return '180px';
    }

    #[Override]
    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getData(): array
    {
        $data = $this->resolved();

        return [
            'labels' => $data['labels'],
            'datasets' => $data['series'],
        ];
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getOptions(): array
    {
        return [
            'plugins' => ['legend' => ['display' => count($this->resolved()['series']) > 1]],
            'scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]],
        ];
    }

    /** @return ListKitChartData */
    private function resolved(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $chart = $this->chart();
        $resource = $this->resource;

        if (! $chart instanceof ListKitChart || ! is_string($resource) || ! is_subclass_of($resource, DeclaresListKit::class) || ! is_subclass_of($resource, Resource::class)) {
            return $this->resolved = ['labels' => [], 'series' => []];
        }

        $query = ListKit::forSite($resource::listKitQuery(), $this->chosenSiteId);
        // Labels are translated, so each locale keeps its own copy.
        $key = ListKit::cacheKey('chart', $resource, $query, [app()->getLocale()]);

        /** @var ListKitChartData $data */
        $data = Cache::remember($key, ListKit::CACHE_SECONDS, static fn (): array => $chart->resolveData($query));

        return $this->resolved = $data;
    }

    private function chart(): ?ListKitChart
    {
        if ($this->declaration === null) {
            $resource = $this->resource;
            $this->declaration = is_string($resource) && is_subclass_of($resource, DeclaresListKit::class) && is_subclass_of($resource, Resource::class) && $resource::canViewAny()
                ? ($resource::listKitChart() ?? false)
                : false;
        }

        return $this->declaration === false ? null : $this->declaration;
    }
}
