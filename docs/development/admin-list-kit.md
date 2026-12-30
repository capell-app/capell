# Admin List Kit

The list kit gives an admin list the same summary and controls as every other list: stat tiles that filter the table, an optional chart, filters collapsed until opened and one primary header action. A resource declares what to count; the kit renders it. Redirects is the first list that uses it.

The tiles and chart follow the **Show resource statistics** admin setting (`AdminSettings::$show_resource_statistics`). When it is off, neither appears. Charts also wait for **Show charts above lists** (`AdminSettings::$show_list_charts`), which is off until somebody wants them.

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
        // Exactly the records the table shows the actor, scoped to their sites.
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
- An empty tile is shown in grey whatever its colour.
- A tile is one line high: its label and its number. Its `description()` shows when somebody points at the tile.

`listKitQuery()` must return exactly the records the table lists, or a tile's count will not match the rows its click shows. Watch for scopes the resource changes: Redirects removes the soft-delete scope from `getEloquentQuery()` so trashed rows can be restored, and its table hides them by default, so its `listKitQuery()` adds `whereNull('deleted_at')`.

On the Pages list the tiles and the chart follow the site that is chosen, by its tab or its filter, and a tile's link keeps that site. The site only narrows `listKitQuery()`, so a count never includes records the actor may not see.

Counts are cached for 60 seconds. The cache key includes the SQL of `listKitQuery()`, so actors with the same site scope share a result and actors with different scopes never do.

## Declare a chart

Return a `ListKitChart` from `listKitChart()`, or null for none:

```php
return ListKitChart::make()
    ->heading(__('…'))
    ->data(fn (Builder $query): array => [
        'labels' => ['1 Dec', '2 Dec'],
        'series' => [['label' => __('…'), 'data' => [3, 5]]],
    ]);
```

The chart stands between the tiles and the list, so declare one only where it helps to read the list. It is left out while every value is zero. It is a bar chart across the full width of the page. The data closure receives a clone of `listKitQuery()` and must return plain arrays, because the result is cached for 60 seconds per site scope and locale, so translated labels never leak between languages. A rolling window that moves at midnight can show the previous day's labels for up to 60 seconds after it.

## Show them on the list page

Return the kit's widgets from the list page:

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
```

On a phone the row of tiles scrolls sideways, so the list stays near the top of the screen.

On the Pages list, and on lists that extend it, setup alerts stand first, then the tiles, then the panels that packages add. Nothing is folded away, so a panel costs everybody the rows it pushes down: prefer a tile.

In the release after Capell 1.0.100, a package adds a tile to the row of any list with `ListTileExtender`. Answer with an empty list for other lists, for somebody who may not see the figure and when there is nothing to act on:

```php
final class UnreadMessagesTile implements ListTileExtender
{
    public function tiles(string $resource, ?int $siteId): array
    {
        return is_a($resource, PageResource::class, true)
            ? [Stat::make('Unread messages', '3')->description('2 today')->color('warning')->url('/admin/messages')]
            : [];
    }

    public function filters(string $resource): array
    {
        return [];
    }
}
```

Tag it in your service provider with `$this->app->tag([UnreadMessagesTile::class], ListTileExtender::TAG)`.

When the tile links to the list itself, narrowed, answer `filters()` with the filter it uses. A list with a table of its own takes them in with `...ListKit::addedFilters(ArticleResource::class)` among its filters.

The admin service provider registers both widgets once, so the resource does not list them in `getWidgets()`. The widgets load lazily, check the actor can view the resource, and keep the resource class locked, so a request cannot point them at another list.

## Collapse the filters

```php
return ListKit::collapsibleFilters($table)->filters([...]);
```

Filters sit in a full-width panel above the list, closed until the toggle is used, laid out in four columns. While they are closed, Capell's own panel shows the toggle at the end of the search row. The toggle shows how many filters are active, and active filters are listed above the table as usual.

A list with more than five filters also passes `ListKit::fewFilters(...)` to `filtersFormSchema()`. The first four stay in sight and the rest sit in a closed "More filters" section, which opens by itself while one of them is in use. Put the four people reach for most first.

## One primary header action

```php
protected function getHeaderActions(): array
{
    return ListKit::primaryWithOverflow(CreateAction::make(), [ExportAction::make(), $importGroup]);
}
```

The first action stays a button; the rest go behind one **More actions** menu. A group inside the menu shows as its own section. Hidden actions drop out, and the menu is left out when nothing is given.

## Known limits

- Tiles link to the list page, so clicking one reloads the page rather than filtering in place, and no tile shows as selected.
- Counts and chart data can be up to 60 seconds old.
- Each tile runs one count query on a cache miss, so keep tile queries on indexed columns.

## Reports: tiles, then findings

A page that reports on the site (Site health, Accessibility readiness) uses the same shape as a list: a row of counts, then the findings, worst first. Render it with `<x-capell-admin::list-kit.report :metrics="..." :findings="..." :empty-state="..." />`, passing `ReportMetricData` and `ReportFindingData`. Each finding shows a severity badge, what is wrong, the record it concerns (name the page and the site, never raw ids) and, when `url` and `actionLabel` are set, a link to fix it. Ids kept in `evidence` under a key ending in `_id` are not shown.

A widget that is a report on its own, such as the dashboard's **Needs attention**, passes `heading` and `description`. They replace the "Findings" heading and show above the empty state too, so the widget needs no section of its own around the finding cards.
