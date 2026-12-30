<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit\Widgets;

use Capell\Admin\Contracts\Extenders\ListTileExtender;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Reactive;
use Override;

/**
 * The stat tiles a resource declares through {@see DeclaresListKit}, above its list. Each
 * tile links to the list with its filter in the address, so it can be bookmarked or shared.
 * Counts are cached for 60 seconds per site scope, and follow the site chosen on the list.
 */
final class ListKitStatsWidget extends StatsOverviewWidget
{
    /** One low row of tiles, which on a phone scrolls sideways (capell-admin.css). */
    public const string TILES_CLASS = 'capell-list-kit-tiles';

    public const string TILE_CLASS = 'capell-list-kit-tile';

    /** @var class-string<resource&DeclaresListKit>|null */
    #[Locked]
    public ?string $resource = null;

    /** The site the list is narrowed to. It only narrows further what this person may see. */
    #[Reactive]
    public ?int $chosenSiteId = null;

    protected static bool $isLazy = true;

    protected ?string $pollingInterval = null;

    #[Override]
    public static function canView(): bool
    {
        return ListKit::showsStatistics();
    }

    #[Override]
    public function getSectionContentComponent(): Component
    {
        return parent::getSectionContentComponent()->extraAttributes(['class' => self::TILES_CLASS]);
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
            $value = $values[$tile->key] ?? 0;
            $colour = $value > 0 ? $tile->getColor() : 'gray';

            $stats[] = Stat::make($tile->getLabel(), number_format($value))
                ->icon($tile->getIcon())
                ->color($colour)
                ->url(ListKit::listUrl($resource, [...$tile->getFilters(), ...ListKit::siteFilter($this->chosenSiteId)]))
                // The tiles are one line high: the number carries the colour, and what a tile
                // means shows when it is pointed at.
                ->extraAttributes(array_filter([
                    'class' => $colour === 'gray' ? self::TILE_CLASS : self::TILE_CLASS . ' fi-color fi-color-' . $colour,
                    'title' => $value > 0 ? $tile->getDescription() : '',
                ]));
        }

        foreach (app()->tagged(ListTileExtender::TAG) as $extender) {
            if (! $extender instanceof ListTileExtender) {
                continue;
            }

            foreach ($extender->tiles($resource, $this->chosenSiteId) as $stat) {
                $stats[] = $stat->extraAttributes(['class' => self::TILE_CLASS], merge: true);
            }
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
     * Each tile's count, keyed by tile.
     *
     * @param  class-string<resource&DeclaresListKit>  $resource
     * @param  list<ListKitTile>  $tiles
     * @return array<string, int>
     */
    private function values(string $resource, array $tiles): array
    {
        $query = ListKit::forSite($resource::listKitQuery(), $this->chosenSiteId);
        $key = ListKit::cacheKey('stats', $resource, $query, array_map(static fn (ListKitTile $tile): string => $tile->key, $tiles));

        /** @var array<string, int> */
        return Cache::remember($key, ListKit::CACHE_SECONDS, static function () use ($tiles, $query): array {
            $values = [];

            foreach ($tiles as $tile) {
                $values[$tile->key] = $tile->count($query);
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
