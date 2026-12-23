<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit;

use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\Widgets\ListKitChartWidget;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Settings\AdminSettings;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Resource;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Entry points of the admin list kit: the stat tiles and chart above a list, collapsed
 * filters, and a header with one primary action. See docs/development/admin-list-kit.md.
 */
final class ListKit
{
    public const int CACHE_SECONDS = 60;

    /**
     * The header widgets for a resource's list page: the stat tiles, then the chart, closed
     * behind "Figures", when the resource declares one.
     *
     * @param  class-string<resource&DeclaresListKit>  $resource
     * @return list<WidgetConfiguration>
     */
    public static function headerWidgets(string $resource): array
    {
        $widgets = [ListKitStatsWidget::make(['resource' => $resource])];

        if ($resource::listKitChart() instanceof ListKitChart) {
            $widgets[] = ListKitChartWidget::make(['resource' => $resource]);
        }

        return $widgets;
    }

    /** Whether lists show their stat tiles and charts: the "Show resource statistics" admin setting. */
    public static function showsStatistics(): bool
    {
        return resolve(AdminSettings::class)->show_resource_statistics;
    }

    /**
     * Filters in a full-width, four-column panel above the list, collapsed until opened.
     * The toggle carries a badge with the number of active filters, so applied filters
     * stay visible.
     */
    public static function collapsibleFilters(Table $table): Table
    {
        return $table
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(4);
    }

    /**
     * One primary header action, with the rest behind a single "More actions" menu.
     * Hidden actions drop out of the menu, and the menu disappears when it is empty.
     *
     * @param  array<int, Action|ActionGroup>  $overflow
     * @return list<Action|ActionGroup>
     */
    public static function primaryWithOverflow(Action $primary, array $overflow): array
    {
        if ($overflow === []) {
            return [$primary];
        }

        // A group inside the menu shows as its own section rather than a second dropdown.
        $overflow = array_map(
            static fn (Action|ActionGroup $action): Action|ActionGroup => $action instanceof ActionGroup ? $action->dropdown(false) : $action,
            array_values($overflow),
        );

        return [
            $primary,
            ActionGroup::make($overflow)
                ->label(__('capell-admin::list_kit.more_actions'))
                ->icon('heroicon-m-ellipsis-vertical')
                ->color('gray')
                ->button(),
        ];
    }

    /**
     * The list page address with a tile's filter state, under the `filters` key the list
     * page reads from its query string.
     *
     * @internal Used by the kit's widgets; not part of the kit's API.
     *
     * @param  class-string<resource>  $resource
     * @param  array<string, array<string, mixed>>  $filters
     */
    public static function listUrl(string $resource, array $filters = []): string
    {
        return $resource::getUrl('index', $filters === [] ? [] : ['filters' => $filters]);
    }

    /**
     * The cache key for one result over a list query: the actor's site scope is part of the
     * SQL, so actors with the same scope share it.
     *
     * @internal Used by the kit's widgets; not part of the kit's API.
     *
     * @param  Builder<Model>  $query
     * @param  list<string>  $parts
     */
    public static function cacheKey(string $kind, string $resource, Builder $query, array $parts = []): string
    {
        return 'capell-admin:list-kit:' . $kind . ':' . hash('sha256', implode('|', [$resource, $query->toRawSql(), ...$parts]));
    }
}
