# Admin List Kit

The list kit gives an admin list the same summary and controls as every other list: stat tiles that filter the table, an optional chart, filters collapsed until opened and one primary header action. A resource declares what to count; the kit renders it. Redirects is the first list that uses it.

The tiles and chart follow the **Show resource statistics** admin setting (`AdminSettings::$show_resource_statistics`). When it is off, neither appears.

## Declare tiles

Implement `Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit` on the resource:

```php
use Capell\Admin\Filament\ListKit\Contracts\DeclaresListKit;
use Capell\Admin\Filament\ListKit\ListKitChart;
use Capell\Admin\Filament\ListKit\ListKitTile;

final class ArticleResource extends SiteScopedResource implements DeclaresListKit
{
    public static function listKitQuery(): Builder
    {
        // The records the list shows the actor, scoped to their sites.
        return static::getEloquentQuery()->setEagerLoads([]);
    }

    public static function listKitTiles(): array
    {
        return [
            ListKitTile::make('total')->label(__('…'))->icon('heroicon-o-document'),
            ListKitTile::make('draft')
                ->label(__('…'))
                ->color('warning')
                ->query(fn (Builder $query): Builder => $query->draft())
                ->filters(['publish_status' => ['value' => 'draft']]),
        ];
    }

    public static function listKitChart(): ?ListKitChart
    {
        return null;
    }
}
```

- `query()` receives a clone of `listKitQuery()` and returns it narrowed; the tile shows its count. A tile without a query counts the whole list.
- `filters()` is the table filter state the tile applies when clicked, keyed by filter name. The tile links to the list page with `?filters[...]`, so the filtered view can be bookmarked or shared. A tile without filters shows the whole list.
- `visibleWhen()` hides a tile until its closure, given a clone of the list query, returns true: for example a health tile that means nothing until a check has run.
- An empty tile is shown in grey whatever its colour.

Counts are cached for 60 seconds. The cache key includes the SQL of `listKitQuery()`, so actors with the same site scope share a result and actors with different scopes never do.

## Declare a chart

Return a `ListKitChart` from `listKitChart()`, or null for none:

```php
return ListKitChart::make()
    ->heading(__('…'))
    ->type('bar')
    ->cacheKeyParts([now('UTC')->toDateString()])
    ->data(fn (Builder $query): array => [
        'labels' => ['1 Dec', '2 Dec'],
        'series' => [['label' => __('…'), 'data' => [3, 5]]],
    ])
    ->description(fn (array $data): string => __('…'));
```

The data closure receives a clone of `listKitQuery()` and must return plain arrays, because the result is cached for 60 seconds per site scope. Add `cacheKeyParts()` when the data also depends on something else, such as the current day of a rolling window.

## Show them on the list page

Return the kit's widgets from the list page and register them on the resource:

```php
// ListArticles
protected function getHeaderWidgets(): array
{
    return ListKit::headerWidgets(static::getResource());
}

public function getHeaderWidgetsColumns(): int|array
{
    return 1;
}

// ArticleResource
public static function getWidgets(): array
{
    return [ListKitStatsWidget::class, ListKitChartWidget::class];
}
```

The widgets load lazily, check the actor can view the resource, and keep the resource class locked, so a request cannot point them at another list.

## Collapse the filters

```php
return ListKit::collapsibleFilters($table, columns: 4)->filters([...]);
```

Filters sit in a full-width panel above the list, closed until the toggle is used. The toggle shows how many filters are active, and active filters are listed above the table as usual.

## One primary header action

```php
protected function getHeaderActions(): array
{
    return ListKit::primaryWithOverflow(CreateAction::make(), [ExportAction::make(), $importGroup]);
}
```

The first action stays a button; the rest go behind one **More actions** menu. A group inside the menu shows as its own section. Hidden actions drop out, and the menu is left out when nothing is given.

## Per-person preferences

`Capell\Admin\Filament\ListKit\Contracts\ListKitPreferences` is the interface the kit uses for per-person list choices (`get` and `put` keyed by user and name). The admin's per-user preference store implements it; until that store is bound, nothing reads or writes preferences.

## Known limits

- Tiles link to the list page, so clicking one reloads the page rather than filtering in place, and no tile shows as selected.
- Counts and chart data can be up to 60 seconds old.
- Each tile runs one count query on a cache miss, so keep tile queries on indexed columns.
