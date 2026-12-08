<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildRecentlyUpdatedAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Filament\Concerns\WorkFirst\ChecksWorkFirstWidgetAccess;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Override;

final class DashboardRecentChangesTable extends TableWidget implements CapellFilamentWidgetContract
{
    use ChecksWorkFirstWidgetAccess;
    use HasDashboardDateRange;

    protected static string $workFirstSettingsKey = 'recent_changes';

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    #[Override]
    public static function canView(): bool
    {
        return self::widgetEnabled('recent_changes', requiresWorkFirst: false);
    }

    #[Override]
    public function table(Table $table): Table
    {
        return $table
            ->heading(__('capell-admin::dashboard.recent_changes'))
            ->records($this->records(...))
            ->paginated(false)
            ->recordUrl(fn (array $record): ?string => $record['url'])
            ->columns([
                TextColumn::make('title')->label(__('capell-admin::dashboard.recent_changes_page'))->wrap(),
                TextColumn::make('status')->label(__('capell-admin::dashboard.recent_changes_status'))->badge()
                    ->color(fn (array $record): string => $record['approval'] ? 'warning' : 'gray'),
                TextColumn::make('site')->label(__('capell-admin::form.site')),
                TextColumn::make('actor')->label(__('capell-admin::dashboard.recent_changes_actor')),
                TextColumn::make('at')->label(__('capell-admin::dashboard.recent_changes_when'))->since(),
            ]);
    }

    /** @return array<string, array{title: string, status: string, site: string, actor: string, at: ?string, url: ?string, approval: bool}> */
    private function records(): array
    {
        $actor = auth()->user();
        if ($actor === null || ! self::canView()) {
            return [];
        }

        $records = [];
        foreach (resolve(BuildRecentlyUpdatedAction::class)->handle($actor, $this->getDashboardSiteId(), $this->getDashboardLanguage(), 5)->items as $index => $item) {
            $records['updated-' . $index] = ['title' => $item->title, 'status' => (string) __('capell-admin::dashboard.recent_changes_updated'), 'site' => $item->siteName, 'actor' => $item->editor, 'at' => $item->updatedAt, 'url' => $item->editUrl, 'approval' => false];
        }

        return $records;
    }
}
