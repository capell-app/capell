<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit;

use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One stat tile above a list: a count of the records a query narrows the list to, and the
 * table filter state that shows the same records when the tile is clicked.
 *
 * The query closure receives a clone of {@see DeclaresListKit::listKitQuery()} and returns
 * it narrowed; the count runs on the result. Without a query the tile counts the whole list.
 */
final class ListKitTile
{
    private string $label = '';

    private ?string $description = null;

    private string $icon = 'heroicon-o-queue-list';

    private string $color = 'primary';

    /** @var (Closure(Builder<Model>): Builder<Model>)|null */
    private ?Closure $query = null;

    /** @var (Closure(Builder<Model>): bool)|null */
    private ?Closure $visible = null;

    /** @var array<string, array<string, mixed>> */
    private array $filters = [];

    private function __construct(public readonly string $key) {}

    public static function make(string $key): self
    {
        return new self($key);
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function description(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function icon(string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    /** The colour while the count is above zero; an empty tile is always grey. */
    public function color(string $color): self
    {
        $this->color = $color;

        return $this;
    }

    /** @param Closure(Builder<Model>): Builder<Model> $query */
    public function query(Closure $query): self
    {
        $this->query = $query;

        return $this;
    }

    /**
     * Show the tile only when the closure, given a clone of the list query, returns true,
     * such as a health tile that only means something once a check has run. The answer is
     * cached with the counts.
     *
     * @param  Closure(Builder<Model>): bool  $visible
     */
    public function visibleWhen(Closure $visible): self
    {
        $this->visible = $visible;

        return $this;
    }

    /**
     * The table filter state the tile applies, keyed by filter name, for example
     * `['status' => ['value' => '1']]`. Empty for a tile that shows the whole list.
     *
     * @param  array<string, array<string, mixed>>  $filters
     */
    public function filters(array $filters): self
    {
        $this->filters = $filters;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getIcon(): string
    {
        return $this->icon;
    }

    public function getColor(): string
    {
        return $this->color;
    }

    /** @return array<string, array<string, mixed>> */
    public function getFilters(): array
    {
        return $this->filters;
    }

    /** @param Builder<Model> $base */
    public function count(Builder $base): int
    {
        $query = clone $base;

        return ($this->query instanceof Closure ? ($this->query)($query) : $query)->count();
    }

    /** @param Builder<Model> $base */
    public function isVisible(Builder $base): bool
    {
        return ! $this->visible instanceof Closure || ($this->visible)(clone $base);
    }
}
