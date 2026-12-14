<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\CanViewWorkFirstAnalyticsAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Contracts\Dashboard\DashboardAudienceWidget;
use Capell\Admin\Filament\Concerns\GatedByRoleAndSettings;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Filament\Concerns\HasDashboardSkeleton;
use Capell\Admin\Support\Dashboard\AdminDashboardDataRequestCache;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

class DashboardTopPagesTable extends TableWidget implements CapellFilamentWidgetContract, DashboardAudienceWidget
{
    use GatedByRoleAndSettings;
    use HasDashboardDateRange;
    use HasDashboardSkeleton;

    protected static string $settingsKey = 'top_pages';

    /** @var list<string> */
    protected static array $rolesConfigKeys = [];

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    #[Override]
    public static function canView(): bool
    {
        return static::canViewCheck() && DashboardTrafficChart::canView();
    }

    #[Override]
    public static function hasRecordedVisits(Authenticatable $actor, string $period, ?int $siteId, ?string $language): bool
    {
        return DashboardTrafficChart::hasRecordedVisits($actor, $period, $siteId, $language);
    }

    /** The name on the card, which the Edit dashboard list reuses so the two never drift apart. */
    public static function cardHeading(): string
    {
        return (string) __('capell-admin::dashboard.top_pages');
    }

    #[Override]
    public function table(Table $table): Table
    {
        return $table->heading(static::cardHeading())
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

        $evaluator = resolve(DashboardSiteEvaluator::class);
        $records = [];
        foreach ($evaluator->siteIds($actor, $this->getDashboardSiteId()) as $siteId) {
            if (! resolve(CanViewWorkFirstAnalyticsAction::class)->handle($actor, $siteId)) {
                continue;
            }

            $snapshot = $evaluator->run($actor, $siteId, fn () => resolve(AdminDashboardDataRequestCache::class)->analyticsSnapshot($actor, $this->getDashboardPeriod(), $siteId, $this->getDashboardLanguage()));
            foreach ($snapshot->topPages as $row) {
                $records[$row['url']] ??= ['title' => $row['url'], 'views' => 0, 'url' => $row['url']];
                $records[$row['url']]['views'] += $row['count'];
            }
        }

        $records = array_values($records);
        usort($records, static fn (array $left, array $right): int => $right['views'] <=> $left['views']);

        return array_slice($records, 0, 5);
    }
}
