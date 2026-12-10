<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Support\Tables;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Table;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;

/**
 * An empty admin list says one thing and offers one next step: "No pages yet."
 * with "New page", or, when a search or filter hides everything, a way to clear
 * it. No icon, no description and no second button compete with that step.
 */
final class OneActionEmptyState
{
    public const string CLEAR_ACTION = 'clear_search_and_filters';

    public static function configure(Table $table): void
    {
        // Dashboard cards hide themselves when empty, so they keep their own handling.
        if ($table->getLivewire() instanceof Widget) {
            return;
        }

        $table
            ->emptyStateHeading(static fn (): string => (string) __('capell-admin::generic.empty_list', [
                'label' => Str::lower($table->getPluralModelLabel()),
            ]))
            ->emptyStateActions([self::clearAction()])
            ->emptyState(static fn (): View => view('capell-admin::filament.tables.empty-state', self::viewData($table)));
    }

    /**
     * @return array{heading: string, action: Action|null}
     */
    public static function viewData(Table $table): array
    {
        $livewire = $table->getLivewire();

        if (self::isNarrowed($table, $livewire)) {
            return [
                'heading' => (string) __('capell-admin::generic.empty_list_narrowed'),
                'action' => self::visible(array_filter(
                    self::flatten($table->getEmptyStateActions()),
                    static fn (Action $action): bool => $action->getName() === self::CLEAR_ACTION,
                )),
            ];
        }

        $action = self::visible(array_filter(
            self::flatten($table->getEmptyStateActions()),
            static fn (Action $action): bool => $action->getName() !== self::CLEAR_ACTION,
        ))
            ?? self::visible(array_filter(self::flatten($table->getHeaderActions()), self::isCreateAction(...)))
            ?? ($livewire instanceof ListRecords
                ? self::visible(array_filter(self::flatten($livewire->getCachedHeaderActions()), self::isCreateAction(...)))
                : null);

        $heading = $table->getEmptyStateHeading();

        return [
            'heading' => $heading instanceof Htmlable ? $heading->toHtml() : $heading,
            'action' => $action,
        ];
    }

    private static function clearAction(): Action
    {
        return Action::make(self::CLEAR_ACTION)
            ->label((string) __('capell-admin::button.clear_search_and_filters'))
            ->visible(static fn (HasTable $livewire): bool => self::isNarrowed($livewire->getTable(), $livewire))
            ->action(static function (HasTable $livewire): void {
                $livewire->resetTableSearch();

                if ($livewire instanceof ListRecords) {
                    $livewire->resetTableColumnSearches();
                    $livewire->resetTableFiltersForm();

                    return;
                }

                $livewire->getTableFiltersForm()->fill();
            });
    }

    private static function isNarrowed(Table $table, HasTable $livewire): bool
    {
        if ($livewire->hasTableSearch() || $livewire->getTableColumnSearchIndicators() !== []) {
            return true;
        }

        return array_any(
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
