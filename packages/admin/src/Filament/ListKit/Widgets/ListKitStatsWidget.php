<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit\Widgets;

use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Filament\Resources\Resource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;
use Override;

/**
 * The stat tiles a resource declares through {@see DeclaresListKit}, above its list. Each
 * tile links to the list with its filter in the address, so it can be bookmarked or shared.
 * Counts are cached for 60 seconds per site scope.
 */
final class ListKitStatsWidget extends StatsOverviewWidget
{
    /** @var class-string<resource&DeclaresListKit>|null */
    #[Locked]
    public ?string $resource = null;

    protected static bool $isLazy = true;

    protected ?string $pollingInterval = null;

    #[Override]
    public static function canView(): bool
    {
        return ListKit::showsStatistics();
    }

    /** @return array<int, Stat> */
    #[Override]
    protected function getStats(): array
    {
        $resource = $this->declaringResource();

        if ($resource === null) {
            return [];
        }

        $tiles = $resource::listKitTiles();
        $values = $this->values($resource, $tiles);
        $stats = [];

        foreach ($tiles as $tile) {
            $value = $values[$tile->key] ?? null;

            if ($value === null) {
                continue;
            }

            $stats[] = Stat::make($tile->getLabel(), number_format($value))
                ->description($tile->getDescription())
                ->icon($tile->getIcon())
                ->color($value > 0 ? $tile->getColor() : 'gray')
                ->url(ListKit::listUrl($resource, $tile->getFilters()));
        }

        return $stats;
    }

    /**
     * Every tile on one row on wide screens.
     *
     * @return array<string, int|null>
     */
    #[Override]
    protected function getColumns(): array
    {
        $count = max(1, count($this->getCachedStats()));

        return ['@xl' => $count, '!@lg' => $count];
    }

    /**
     * Each visible tile's count, keyed by tile; a hidden tile is null.
     *
     * @param  class-string<resource&DeclaresListKit>  $resource
     * @param  list<ListKitTile>  $tiles
     * @return array<string, int|null>
     */
    private function values(string $resource, array $tiles): array
    {
        $query = $resource::listKitQuery();
        $key = ListKit::cacheKey('stats', $resource, $query, array_map(static fn (ListKitTile $tile): string => $tile->key, $tiles));

        /** @var array<string, int|null> */
        return Cache::remember($key, ListKit::CACHE_SECONDS, static function () use ($tiles, $query): array {
            $values = [];

            foreach ($tiles as $tile) {
                $values[$tile->key] = $tile->isVisible($query) ? $tile->count($query) : null;
            }

            return $values;
        });
    }

    /** @return class-string<resource&DeclaresListKit>|null */
    private function declaringResource(): ?string
    {
        return is_string($this->resource) && is_subclass_of($this->resource, DeclaresListKit::class) && is_subclass_of($this->resource, Resource::class) && $this->resource::canViewAny()
            ? $this->resource
            : null;
    }
}
