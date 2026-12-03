<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Contracts\Dashboard\DashboardAudienceWidget;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Support\Dashboard\AdminDashboardDataRequestCache;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

class DashboardTopPagesTable extends TableWidget implements CapellFilamentWidgetContract, DashboardAudienceWidget
{
    use GatedByRoleAndSettings;
    use HasDashboardDateRange;

    protected static string $settingsKey = 'top_pages';

    /** @var list<string> */
    protected static array $rolesConfigKeys = ['admin', 'super_admin'];

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    #[Override]
    public static function hasRecordedVisits(Authenticatable $actor, string $period, ?int $siteId, ?string $language): bool
    {
        return DashboardTrafficChart::hasRecordedVisits($actor, $period, $siteId, $language);
    }

    #[Override]
    public function table(Table $table): Table
    {
        return $table->heading(__('capell-admin::dashboard.top_pages'))
            ->records($this->records(...))->paginated(false)
            ->recordUrl(fn (array $record): ?string => $record['url'])
            ->emptyStateHeading(__('capell-admin::dashboard.top_pages_empty'))
            ->columns([
                TextColumn::make('title')->label(__('capell-admin::dashboard.recent_changes_page'))->wrap(),
                TextColumn::make('views')->label(__('capell-admin::dashboard.analytics_views'))->numeric(),
            ]);
    }

    protected function rejectInvalidWorkFirstScope(): bool
    {
        return true;
    }

    /** @return list<array{title: string, views: int, url: ?string}> */
    protected function records(): array
    {
        $actor = auth()->user();
        if ($actor === null || ! static::canView()) {
            return [];
        }

        $snapshot = resolve(AdminDashboardDataRequestCache::class)->analyticsSnapshot($actor, $this->getDashboardPeriod(), $this->getDashboardSiteId(), $this->getDashboardLanguage());

        return array_map(static fn (array $row): array => ['title' => $row['url'], 'views' => $row['count'], 'url' => $row['url']], $snapshot->topPages);
    }
}
