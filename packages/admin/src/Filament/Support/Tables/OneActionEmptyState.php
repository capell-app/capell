<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Support\Tables;

use Capell\Core\Support\Content\RecordTypeName;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Arr;

/**
 * An empty admin list says one thing and offers one next step: "No pages yet."
 * with "New page", or, when a search or filter hides everything, a way to clear
 * it. No icon, no description and no second button compete with that step.
 */
final class OneActionEmptyState
{
    public static function configure(Table $table): void
    {
        // Dashboard cards hide themselves when empty, so they keep their own handling.
        if ($table->getLivewire() instanceof Widget) {
            return;
        }

        $table
            ->emptyStateHeading(static fn (): string => (string) __('capell-admin::generic.empty_list', [
                'label' => RecordTypeName::inSentence($table->getPluralModelLabel()),
            ]))
            ->emptyState(static fn (): View => view('capell-admin::filament.tables.empty-state', self::viewData($table)));
    }

    /**
     * @return array{heading: string, action: Action|null, clears: bool}
     */
    public static function viewData(Table $table): array
    {
        $livewire = $table->getLivewire();

        if (self::isNarrowed($table, $livewire)) {
            // A plain call to the list's own clear-all method, rather than a table action, so it
            // works on lists that replace their empty-state actions (such as relation managers).
            return [
                'heading' => self::showsOnlyDeleted($table, $livewire)
                    ? (string) __('capell-admin::generic.empty_list_deleted', ['label' => RecordTypeName::inSentence($table->getPluralModelLabel())])
                    : (string) __('capell-admin::generic.empty_list_narrowed'),
                'action' => null,
                'clears' => true,
            ];
        }

        $action = self::visible(self::flatten($table->getEmptyStateActions()))
            ?? self::visible(array_filter(self::flatten($table->getHeaderActions()), self::isCreateAction(...)))
            ?? ($livewire instanceof ListRecords
                ? self::visible(array_filter(self::flatten($livewire->getCachedHeaderActions()), self::isCreateAction(...)))
                : null);

        $heading = $table->getEmptyStateHeading();

        return [
            'heading' => $heading instanceof Htmlable ? $heading->toHtml() : $heading,
            'action' => $action,
            'clears' => false,
        ];
    }

    /** The list holds only deleted records and nothing else narrows it, so an empty one means nothing is deleted. */
    private static function showsOnlyDeleted(Table $table, HasTable $livewire): bool
    {
        if (self::isSearched($livewire)) {
            return false;
        }

        $narrowing = self::narrowingFilters($table);
        $filter = Arr::first($narrowing);
        $value = $filter instanceof TrashedFilter ? ($filter->getState()['value'] ?? null) : null;

        // Filament's "Only deleted records" is the filter's false answer.
        return count($narrowing) === 1 && filled($value) && ! (bool) $value;
    }

    private static function isNarrowed(Table $table, HasTable $livewire): bool
    {
        if (self::isSearched($livewire)) {
            return true;
        }

        return self::narrowingFilters($table) !== [];
    }

    private static function isSearched(HasTable $livewire): bool
    {
        if ($livewire->hasTableSearch()) {
            return true;
        }

        return $livewire->getTableColumnSearchIndicators() !== [];
    }

    /** @return array<array-key, BaseFilter> */
    private static function narrowingFilters(Table $table): array
    {
        return array_filter(
            $table->getFilters(),
            static fn (BaseFilter $filter): bool => $filter->getIndicators() !== [] && ! self::isAtDefault($filter),
        );
    }

    /** A filter that starts switched on (such as "Published only") does not count as the person narrowing the list. */
    private static function isAtDefault(BaseFilter $filter): bool
    {
        $default = $filter->getDefaultState();

        if ($default === null) {
            return false;
        }

        $state = $filter->getState();

        if (is_array($default)) {
            return $state === $default;
        }

        $value = $state['value'] ?? null;

        return is_scalar($value) && (string) $value === (string) $default;
    }

    private static function isCreateAction(Action $action): bool
    {
        return $action instanceof CreateAction || $action->getName() === 'create';
    }

    /**
     * @param  array<int|string, Action|ActionGroup>  $actions
     * @return list<Action>
     */
    private static function flatten(array $actions): array
    {
        $flat = [];

        foreach ($actions as $action) {
            if ($action instanceof ActionGroup) {
                array_push($flat, ...array_values($action->getFlatActions()));

                continue;
            }

            $flat[] = $action;
        }

        return $flat;
    }

    /**
     * @param  array<int|string, Action>  $actions
     */
    private static function visible(array $actions): ?Action
    {
        foreach ($actions as $action) {
            if ($action->isVisible()) {
                return $action;
            }
        }

        return null;
    }
}
