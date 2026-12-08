<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit;

use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A small chart above a list. The data closure receives a clone of
 * {@see DeclaresListKit::listKitQuery()} and returns labels and series, for example
 * `['labels' => ['1 Dec', '2 Dec'], 'series' => [['label' => 'Hits', 'data' => [3, 5]]]]`.
 * The result is cached for 60 seconds per site scope, so it must be plain arrays.
 *
 * @phpstan-type ListKitChartData array{labels: list<string>, series: list<array{label: string, data: list<int|float>}>}
 */
final class ListKitChart
{
    private string $heading = '';

    /** @var (Closure(ListKitChartData): ?string)|null */
    private ?Closure $description = null;

    private string $type = 'bar';

    private string $maxHeight = '180px';

    /** @var Closure(Builder<Model>): ListKitChartData */
    private Closure $data;

    /** @var list<string> */
    private array $cacheKeyParts = [];

    private function __construct()
    {
        $this->data = static fn (): array => ['labels' => [], 'series' => []];
    }

    public static function make(): self
    {
        return new self;
    }

    public function heading(string $heading): self
    {
        $this->heading = $heading;

        return $this;
    }

    /** @param Closure(ListKitChartData): ?string $description */
    public function description(Closure $description): self
    {
        $this->description = $description;

        return $this;
    }

    /** A Chart.js type: bar or line. */
    public function type(string $type): self
    {
        $this->type = $type;

        return $this;
    }

    public function maxHeight(string $maxHeight): self
    {
        $this->maxHeight = $maxHeight;

        return $this;
    }

    /** @param Closure(Builder<Model>): ListKitChartData $data */
    public function data(Closure $data): self
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Extra cache key parts for data that changes with more than the site scope, such as
     * the current day for a rolling window.
     *
     * @param  list<string>  $parts
     */
    public function cacheKeyParts(array $parts): self
    {
        $this->cacheKeyParts = $parts;

        return $this;
    }

    public function getHeading(): string
    {
        return $this->heading;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getMaxHeight(): string
    {
        return $this->maxHeight;
    }

    /** @return list<string> */
    public function getCacheKeyParts(): array
    {
        return $this->cacheKeyParts;
    }

    /**
     * @param  Builder<Model>  $base
     * @return ListKitChartData
     */
    public function resolveData(Builder $base): array
    {
        return ($this->data)(clone $base);
    }

    /** @param ListKitChartData $data */
    public function resolveDescription(array $data): ?string
    {
        return $this->description instanceof Closure ? ($this->description)($data) : null;
    }
}
