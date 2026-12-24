<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard;

use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Filament\Concerns\HasDashboardSkeleton;
use Capell\Admin\Filament\Concerns\WorkFirst\ChecksWorkFirstWidgetAccess;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Override;

final class DashboardApprovalsTable extends TableWidget implements CapellFilamentWidgetContract
{
    use ChecksWorkFirstWidgetAccess;
    use HasDashboardDateRange;
    use HasDashboardSkeleton;

    protected static string $workFirstSettingsKey = 'approval_queue';

    protected int|string|array $columnSpan = ['default' => 'full', 'lg' => 1];

    #[Override]
    public static function canView(): bool
    {
        $actor = auth()->user();
        if ($actor === null || ! self::widgetEnabled('approval_queue')) {
            return false;
        }

        $access = resolve(DashboardApprovalsDataProvider::class)->build($actor, null, 0);

        return $access->available && $access->canReview;
    }

    #[Override]
    public function table(Table $table): Table
    {
        return $table->heading(__('capell-admin::dashboard.approval_queue'))
            ->records($this->records(...))->paginated(false)
            ->emptyStateHeading(__('capell-admin::dashboard.approval_queue_empty'))
            ->recordUrl(fn (array $record): string => $record['url'])
            ->columns([
                TextColumn::make('title')->label(__('capell-admin::dashboard.recent_changes_page'))->wrap(),
                TextColumn::make('site')->label(__('capell-admin::form.site'))->wrap(),
                TextColumn::make('submitter')->label(__('capell-admin::dashboard.recent_changes_actor'))->wrap(),
                TextColumn::make('submitted')->label(__('capell-admin::dashboard.recent_changes_when'))->since(),
            ]);
    }

    /** @return array<string, array{title: string, site: string, submitter: string, submitted: ?string, url: string}> */
    private function records(): array
    {
        $actor = auth()->user();
        if ($actor === null || ! self::canView()) {
            return [];
        }

        $data = resolve(DashboardApprovalsDataProvider::class)->build($actor, $this->getDashboardSiteId(), 5, $this->getDashboardLanguage());
        $records = [];
        if ($data->available && $data->canReview) {
            foreach ($data->items as $item) {
                // A page and another record can share an id; their addresses differ.
                $records[$item->pageId . '-' . hash('xxh32', $item->reviewUrl)] = ['title' => $item->title, 'site' => $item->siteName, 'submitter' => $item->submitter, 'submitted' => $item->submittedAt, 'url' => $item->reviewUrl];
            }
        }

        return $records;
    }
}
