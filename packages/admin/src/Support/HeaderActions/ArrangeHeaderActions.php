<?php

declare(strict_types=1);

namespace Capell\Admin\Support\HeaderActions;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;

/**
 * Lays out a page's header actions as one visible primary button plus an Actions menu,
 * so a header never shows a row of competing buttons.
 */
final class ArrangeHeaderActions
{
    /** Actions that are the main job of the page when they are offered. */
    private const array PRIMARY_NAMES = ['save', 'create'];

    /** Colours that mark a secondary, cautionary or destructive action, never the primary one. */
    private const array SECONDARY_COLOURS = ['danger', 'warning', 'gray'];

    /**
     * @param  array<Action|ActionGroup>  $actions
     * @return array<Action|ActionGroup>
     */
    public static function run(array $actions, Component $livewire): array
    {
        $visible = array_values(array_filter(
            $actions,
            static fn (Action|ActionGroup $action): bool => $action->isVisible(),
        ));

        if (count($visible) <= 1) {
            return $visible;
        }

        $primary = self::primary($visible);

        $menu = array_values(array_map(
            static fn (Action|ActionGroup $action): Action|ActionGroup => $action instanceof ActionGroup
                ? $action->dropdown(false)
                : $action,
            array_filter($visible, static fn (Action|ActionGroup $action): bool => $action !== $primary),
        ));

        $group = ActionGroup::make($menu)
            ->button()
            ->color('gray')
            ->icon(Heroicon::ChevronDown)
            ->iconPosition(IconPosition::After)
            ->dropdownPlacement('bottom-end')
            ->livewire($livewire);

        return $primary instanceof Action ? [$primary, $group] : [$group];
    }

    /**
     * @param  list<Action|ActionGroup>  $actions
     */
    private static function primary(array $actions): ?Action
    {
        $candidates = array_values(array_filter(
            $actions,
            static fn (Action|ActionGroup $action): bool => $action instanceof Action,
        ));

        foreach ($candidates as $action) {
            if (in_array($action->getName(), self::PRIMARY_NAMES, true)) {
                return $action;
            }
        }

        foreach ($candidates as $action) {
            if (in_array($action->getColor(), self::SECONDARY_COLOURS, true)) {
                continue;
            }

            // An action that asks for confirmation is risky enough to stay one step away.
            if ($action->isConfirmationRequired()) {
                continue;
            }

            return $action;
        }

        return null;
    }
}
