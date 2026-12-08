<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit;

use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A small bar chart above a list. The data closure receives a clone of
 * {@see DeclaresListKit::listKitQuery()} and returns labels and series, for example
 * `['labels' => ['1 Dec', '2 Dec'], 'series' => [['label' => 'Hits', 'data' => [3, 5]]]]`.
 * The result is cached for 60 seconds per site scope and locale, so it must be plain arrays.
 *
 * @phpstan-type ListKitChartData array{labels: list<string>, series: list<array{label: string, data: list<int|float>}>}
 */
final class ListKitChart
{
    private string $heading = '';

    /** @var Closure(Builder<Model>): ListKitChartData */
    private Closure $data;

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

    /** @param Closure(Builder<Model>): ListKitChartData $data */
    public function data(Closure $data): self
    {
        $this->data = $data;

        return $this;
    }

    public function getHeading(): string
    {
        return $this->heading;
    }

    /**
     * @param  Builder<Model>  $base
     * @return ListKitChartData
     */
    public function resolveData(Builder $base): array
    {
        return ($this->data)(clone $base);
    }
}
