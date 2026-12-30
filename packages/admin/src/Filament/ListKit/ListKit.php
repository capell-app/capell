<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\ListKit;

use Capell\Admin\Contracts\Extenders\ListTileExtender;
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\Widgets\ListKitChartWidget;
use Capell\Admin\Filament\ListKit\Widgets\ListKitStatsWidget;
use Capell\Admin\Settings\AdminSettings;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\BaseFilter;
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

    private const int FILTERS_IN_SIGHT = 4;

    /**
     * The header widgets for a resource's list page: the stat tiles, then the chart when the resource declares one.
     *
     * @param  class-string<resource&DeclaresListKit>  $resource
     * @return list<WidgetConfiguration>
     */
    public static function headerWidgets(string $resource): array
    {
        $widgets = [ListKitStatsWidget::make(['resource' => $resource])];

        if (self::showsCharts() && $resource::listKitChart() instanceof ListKitChart) {
            $widgets[] = ListKitChartWidget::make(['resource' => $resource]);
        }

        return $widgets;
    }

    /** Whether lists show their stat tiles and charts: the "Show resource statistics" admin setting. */
    public static function showsStatistics(): bool
    {
        return resolve(AdminSettings::class)->show_resource_statistics;
    }

    /** Whether lists show a chart above them: the "Show charts above lists" admin setting, off until it is wanted. */
    public static function showsCharts(): bool
    {
        return self::showsStatistics() && resolve(AdminSettings::class)->show_list_charts;
    }

    /**
     * The filters that the tiles of other packages narrow a list to. The table of a list with such tiles adds them.
     *
     * @param  class-string<DeclaresListKit>  $resource
     * @return list<BaseFilter>
     */
    public static function addedFilters(string $resource): array
    {
        $filters = [];

        foreach (app()->tagged(ListTileExtender::TAG) as $extender) {
            if ($extender instanceof ListTileExtender) {
                $filters = [...$filters, ...$extender->filters($resource)];
            }
        }

        return $filters;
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
     * For `filtersFormSchema()`: the first four filters stay in sight and the rest sit in a
     * closed "More filters" section. It opens by itself while one of them is in use. A list
     * with five filters or fewer shows them all.
     *
     * @param  array<array-key, Component>  $filters  in the order to show them
     * @return list<Component>
     */
    public static function fewFilters(array $filters): array
    {
        $filters = array_values($filters);

        if (count($filters) <= self::FILTERS_IN_SIGHT + 1) {
            return $filters;
        }

        $rest = array_slice($filters, self::FILTERS_IN_SIGHT);
        $names = array_map(static fn (Component $filter): string => (string) $filter->getKey(isAbsolute: false), $rest);

        return [
            ...array_slice($filters, 0, self::FILTERS_IN_SIGHT),
            Section::make(__('capell-admin::list_kit.more_filters', ['count' => count($rest)]))
                // Not inherited, so each filter keeps its own key and state path.
                ->key('more_filters', isInheritable: false)
                ->compact()
                ->columnSpanFull()
                ->columns(4)
                ->collapsed(static fn (HasTable $livewire): bool => collect($livewire->getTable()->getFilters())
                    ->only($names)
                    ->every(static fn (BaseFilter $filter): bool => $filter->getActiveCount() === 0))
                ->schema($rest),
        ];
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
     * The list query for the one site a list is narrowed to, or for every site this person may see. Figures above a
     * list that shows one site count that site.
     *
     * @internal Used by the kit's widgets; not part of the kit's API.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function forSite(Builder $query, ?int $siteId): Builder
    {
        return $siteId === null ? $query : $query->where($query->qualifyColumn('site_id'), $siteId);
    }

    /**
     * The filter state that keeps a tile's list on the chosen site.
     *
     * @internal Used by the kit's widgets; not part of the kit's API.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function siteFilter(?int $siteId): array
    {
        return $siteId === null ? [] : ['site_id' => ['value' => (string) $siteId]];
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
