<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit\Contracts;

use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A Filament resource that shows the list kit's stat tiles and chart above its list.
 * The kit widgets read everything from this declaration, so a resource opts in by
 * implementing it and adding the widgets to its list page.
 */
interface DeclaresListKit
{
    /**
     * The records the list shows the current actor, already scoped to the sites they can
     * access. Tile queries and the chart start from a fresh clone of it, and its SQL keys
     * the 60-second cache, so two actors with the same site scope share one result.
     *
     * @return Builder<Model>
     */
    public static function listKitQuery(): Builder;

    /** @return list<ListKitTile> */
    public static function listKitTiles(): array;

    public static function listKitChart(): ?ListKitChart;
}
