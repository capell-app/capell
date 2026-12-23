<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Tables\Columns\Page;

use BackedEnum;
use Capell\Admin\Actions\Reports\BuildPublishingReadinessReportAction;
use Capell\Admin\Contracts\Pages\PageTableStatusResolver;
use Capell\Admin\Data\Pages\PageTableStatusData;
use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Page;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The page's publish status badge. A page with a Critical publishing-readiness finding also shows a
 * red Blocked badge before it, so a status a package resolver supplies (a workflow step, say) stays visible.
 * A page that was taken off the site is meant to be off it, so nothing about it is blocked.
 */
class PagePublishStatusColumn extends TextColumn
{
    /** @var array<int|string, PageTableStatusData> */
    private array $statuses = [];

    /**
     * Critical publishing-readiness findings of the rows on this table page, read once for all of them.
     *
     * @var array<int|string, list<ReportFindingData>>
     */
    private array $blockers = [];

    /** @var array<int|string, true> */
    private array $blockersChecked = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::table.publish_status'))
            ->badge()
            ->alignCenter()
            ->width(0)
            ->toggleable()
            ->getStateUsing(fn (Model&Pageable&Publishable $record): array => $this->badges($record))
            ->tooltip(fn (Model&Pageable&Publishable $record): ?string => $this->tooltipFor($record))
            ->color(fn (string $state, Model&Pageable&Publishable $record): string => $this->isBlockedState($state) ? 'danger' : $this->status($record)->color)
            ->icon(fn (string $state, Model&Pageable&Publishable $record): BackedEnum|string|null => $this->isBlockedState($state) ? 'heroicon-m-no-symbol' : $this->status($record)->icon);
    }

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>&Publishable  $page
     * @return list<string>
     */
    private function badges(Model&Pageable&Publishable $page): array
    {
        $status = $this->status($page)->shortLabel;

        return $this->blockersFor($page) === [] ? [$status] : [$this->blockedLabel(), $status];
    }

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>&Publishable  $page
     */
    private function tooltipFor(Model&Pageable&Publishable $page): ?string
    {
        $findings = $this->blockersFor($page);
        $tooltip = $this->status($page)->tooltip;

        if ($findings === []) {
            return $tooltip;
        }

        $blocked = (string) __('capell-admin::table.publish_status_blocked_tooltip', [
            'reasons' => implode('; ', array_map(static fn (ReportFindingData $finding): string => $finding->title, $findings)),
        ]);

        return $tooltip === null ? $blocked : $blocked . ' ' . $tooltip;
    }

    private function isBlockedState(string $state): bool
    {
        return $state === $this->blockedLabel();
    }

    private function blockedLabel(): string
    {
        return (string) __('capell-admin::table.publish_status_blocked');
    }

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>&Publishable  $page
     */
    private function status(Model&Pageable&Publishable $page): PageTableStatusData
    {
        $key = $page->getKey() ?? spl_object_id($page);

        return $this->statuses[$key] ??= $this->resolver()->resolve($page);
    }

    /**
     * @template TModel of Model
     *
     * @param  Model&Pageable<TModel>&Publishable  $page
     * @return list<ReportFindingData>
     */
    private function blockersFor(Model&Pageable&Publishable $page): array
    {
        $key = $page->getKey();

        if (! $page instanceof Page || $key === null || $page->publishVisibilityState() === PublishVisibilityStateEnum::expired) {
            return [];
        }

        if (! array_key_exists($key, $this->blockersChecked)) {
            $ids = array_values(array_unique([...$this->tablePageIds(), $key]));

            $this->blockers += BuildPublishingReadinessReportAction::make()->criticalFindings($ids);
            $this->blockersChecked += array_fill_keys($ids, true);
        }

        return $this->blockers[$key] ?? [];
    }

    /** @return list<int|string> */
    private function tablePageIds(): array
    {
        $records = $this->getLivewire()->getTableRecords();
        $ids = [];

        foreach ($records instanceof Collection ? $records : $records->items() as $record) {
            if ($record instanceof Page && $record->getKey() !== null) {
                $ids[] = $record->getKey();
            }
        }

        return $ids;
    }

    private function resolver(): PageTableStatusResolver
    {
        return resolve(PageTableStatusResolver::class);
    }
}
