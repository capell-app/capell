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
use Override;

/**
 * The chart a resource declares through {@see DeclaresListKit}, above its list. The data is
 * cached for 60 seconds per site scope.
 *
 * @phpstan-import-type ListKitChartData from ListKitChart
 */
final class ListKitChartWidget extends ChartWidget
{
    /** @var class-string<resource&DeclaresListKit>|null */
    #[Locked]
    public ?string $resource = null;

    protected static bool $isLazy = true;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    /** @var ListKitChartData|null */
    private ?array $resolved = null;

    /** The declaration, read once per request: false when there is none. */
    private ListKitChart|false|null $declaration = null;

    #[Override]
    public static function canView(): bool
    {
        return ListKit::showsStatistics();
    }

    #[Override]
    public function getHeading(): ?string
    {
        return $this->chart()?->getHeading();
    }

    #[Override]
    public function getDescription(): ?string
    {
        return $this->chart()?->resolveDescription($this->resolved());
    }

    #[Override]
    protected function getMaxHeight(): ?string
    {
        return $this->chart()?->getMaxHeight();
    }

    #[Override]
    protected function getType(): string
    {
        return $this->chart()?->getType() ?? 'bar';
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

        $query = $resource::listKitQuery();
        $key = ListKit::cacheKey('chart', $resource, $query, $chart->getCacheKeyParts());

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
