<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildWorkFirstPublishingAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Filament\Concerns\WorkFirst\ChecksWorkFirstWidgetAccess;
use Carbon\CarbonImmutable;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Pagination\LengthAwarePaginator;
use Override;

final class DashboardScheduledPublishingTable extends TableWidget implements CapellFilamentWidgetContract
{
    use ChecksWorkFirstWidgetAccess;
    use HasDashboardDateRange;

    protected static string $workFirstSettingsKey = 'scheduled_publishing';

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    #[Override]
    public static function canView(): bool
    {
        return self::widgetEnabled('scheduled_publishing', requiresWorkFirst: false);
    }

    #[Override]
    public function table(Table $table): Table
    {
        return $table->heading(__('capell-admin::dashboard.scheduled_publishing'))
            ->records($this->records(...))->paginated([5, 10])->defaultPaginationPageOption(5)
            ->defaultGroup(Group::make('day')->label(__('capell-admin::dashboard.scheduled_day'))->getTitleFromRecordUsing(fn (array $record): string => CarbonImmutable::parse($record['day'])->format('D j M Y')))
            ->recordUrl(fn (array $record): ?string => $record['url'])
            ->emptyStateHeading(__('capell-admin::dashboard.scheduled_empty'))
            ->columns([
                TextColumn::make('title')->label(__('capell-admin::dashboard.recent_changes_page'))->wrap(),
                TextColumn::make('time')->label(__('capell-admin::dashboard.scheduled_time')),
                TextColumn::make('readiness')->label(__('capell-admin::dashboard.recent_changes_status'))->badge()
                    ->color(fn (array $record): string => $record['ready'] ? 'success' : 'warning')
                    ->description(fn (array $record): string => $record['reasons'])->wrap(),
            ]);
    }

    /** @return LengthAwarePaginator<int, array{day: string, title: string, time: string, readiness: string, ready: bool, reasons: string, url: ?string}> */
    private function records(int|string $page, int|string|null $recordsPerPage): LengthAwarePaginator
    {
        $actor = auth()->user();
        $rows = [];
        if ($actor !== null && self::canView()) {
            foreach (BuildWorkFirstPublishingAction::run($actor, $this->getDashboardSiteId(), $this->getDashboardLanguage(), 14) as $item) {
                $at = CarbonImmutable::parse($item->scheduledAt);
                if ($at->toDateString() >= CarbonImmutable::today()->addDays(14)->toDateString()) {
                    continue;
                }

                $rows[] = ['day' => $at->toDateString(), 'title' => $item->title, 'time' => $at->format('H:i T'), 'readiness' => $item->readinessLabel ?? (string) ($item->readiness === 'ready' ? __('capell-admin::dashboard.scheduled_ready') : __('capell-admin::dashboard.scheduled_blocked')), 'ready' => $item->readiness === 'ready', 'reasons' => implode(' · ', $item->reasons), 'url' => $item->url];
            }
        }

        $perPage = is_numeric($recordsPerPage) ? max(1, min(100, (int) $recordsPerPage)) : 5;
        $current = max(1, (int) $page);

        return new LengthAwarePaginator(array_slice($rows, ($current - 1) * $perPage, $perPage), count($rows), $perPage, $current);
    }
}
