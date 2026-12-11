<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Actions\Dashboard\BuildRecentlyUpdatedAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Filament\Concerns\HasDashboardSkeleton;
use Capell\Admin\Filament\Concerns\WorkFirst\ChecksWorkFirstWidgetAccess;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Livewire\Attributes\Locked;
use Override;

final class DashboardRecentChangesTable extends TableWidget implements CapellFilamentWidgetContract
{
    use ChecksWorkFirstWidgetAccess;
    use HasDashboardDateRange;
    use HasDashboardSkeleton;

    /** Set by the work-first dashboard, where this table shares a row with Needs approval. */
    #[Locked]
    public bool $workFirstLayout = false;

    protected static string $workFirstSettingsKey = 'recent_changes';

    protected int|string|array $columnSpan = 'full';

    #[Override]
    public static function canView(): bool
    {
        return self::widgetEnabled('recent_changes', requiresWorkFirst: false);
    }

    /** @return int|string|array<string, int|string|null> */
    #[Override]
    #[Unexposed]
    public function getColumnSpan(): int|string|array
    {
        return $this->workFirstLayout ? ['default' => 'full', 'lg' => 1] : parent::getColumnSpan();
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
                // Phones keep the page, who changed it and when; the rest pushed those off the right edge.
                TextColumn::make('status')->label(__('capell-admin::dashboard.recent_changes_status'))->badge()
                    ->color(fn (array $record): string => $record['approval'] ? 'warning' : 'gray')
                    ->visibleFrom('md'),
                TextColumn::make('site')->label(__('capell-admin::form.site'))->visibleFrom('md'),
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
