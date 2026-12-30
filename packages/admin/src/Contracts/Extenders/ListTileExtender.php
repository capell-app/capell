<?php

declare(strict_types=1);

namespace Capell\Admin\Contracts\Extenders;

use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Filament\Tables\Filters\BaseFilter;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Adds a tile to the row of tiles above an admin list, for one figure that somebody has to act on. Answer with no tile
 * for another list, for somebody who may not see the figure, and when there is nothing worth saying.
 *
 * It is asked whenever the row is drawn: keep what you counted for a minute.
 */
interface ListTileExtender
{
    public const string TAG = 'capell-admin:list-tile-extender';

    /**
     * @param  class-string<DeclaresListKit>  $resource  the resource whose list it is
     * @param  int|null  $siteId  the site the list is narrowed to
     * @return list<Stat>
     */
    public function tiles(string $resource, ?int $siteId): array;

    /**
     * The filters your tiles narrow this list to, where the list does not have them already. Answer with none for
     * another list.
     *
     * @param  class-string<DeclaresListKit>  $resource
     * @return list<BaseFilter>
     */
    public function filters(string $resource): array;
}
