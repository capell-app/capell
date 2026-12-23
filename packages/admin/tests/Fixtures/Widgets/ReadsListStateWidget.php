<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Widgets;

use Capell\Admin\Contracts\Extenders\PageResourceWidgetExtender;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Override;

/** A package's figures above a page list, following what the person searches, sorts and filters. */
final class ReadsListStateWidget extends StatsOverviewWidget implements PageResourceWidgetExtender
{
    use InteractsWithPageTable;

    public ?string $resource = null;

    protected static bool $isLazy = false;

    #[Override]
    public function getWidgets(): array
    {
        return [self::class];
    }

    #[Override]
    protected function getStats(): array
    {
        return [
            Stat::make('Listed', 'listed:' . $this->tableRecordsCount),
            Stat::make('Search', 'search:' . $this->tableSearch),
            Stat::make('Sort', 'sort:' . $this->tableSort),
            Stat::make('Page', 'page:' . ($this->paginators['page'] ?? 1)),
            Stat::make('Site filter', 'site:' . ($this->tableFilters['site_id']['value'] ?? '')),
            Stat::make('Tab', 'tab:' . $this->activeTab),
            Stat::make('Resource', 'resource:' . class_basename((string) $this->resource)),
        ];
    }
}
