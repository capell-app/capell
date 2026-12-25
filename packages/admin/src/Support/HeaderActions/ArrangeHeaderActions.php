<?php

declare(strict_types=1);

namespace Capell\Admin\Support\HeaderActions;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;

/**
 * Lays out a page's header actions as one visible primary button plus a More menu,
 * so a header never shows a row of competing buttons. On an edit page Save is the
 * only primary action; when Save sits below the form the header shows just the menu.
 * Red actions such as Delete go last in the menu, even when nothing else is in it.
 */
final class ArrangeHeaderActions
{
    /** A long menu scrolls inside itself, so its last entry is never below the bottom of the window. */
    public const string MENU_MAX_HEIGHT = 'max(12rem, calc(100dvh - 14rem))';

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

        if ($visible === [] || (count($visible) === 1 && ! self::isDanger($visible[0]))) {
            return $visible;
        }

        $primary = self::primary($visible, allowFallback: ! $livewire instanceof EditRecord);

        $menu = array_values(array_map(
            static fn (Action|ActionGroup $action): Action|ActionGroup => $action instanceof ActionGroup
                ? $action->dropdown(false)
                : $action,
            array_filter($visible, static fn (Action|ActionGroup $action): bool => $action !== $primary),
        ));

        // Delete last, and apart from the rest: a group of its own draws a line above it.
        $dangerous = array_values(array_filter($menu, self::isDanger(...)));
        $others = array_values(array_filter($menu, static fn (Action|ActionGroup $action): bool => ! self::isDanger($action)));

        if ($others !== [] && $dangerous !== []) {
            $menu = [...$others, ActionGroup::make($dangerous)->dropdown(false)];
        }

        $group = ActionGroup::make($menu)
            ->label(__('capell-admin::button.more'))
            ->button()
            ->color('gray')
            ->icon(Heroicon::ChevronDown)
            ->iconPosition(IconPosition::After)
            ->dropdownPlacement('bottom-end')
            ->dropdownMaxHeight(self::MENU_MAX_HEIGHT)
            ->livewire($livewire);

        return $primary instanceof Action ? [$primary, $group] : [$group];
    }

    /**
     * @param  list<Action|ActionGroup>  $actions
     */
    private static function primary(array $actions, bool $allowFallback): ?Action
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

        if (! $allowFallback) {
            return null;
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

    private static function isDanger(Action|ActionGroup $action): bool
    {
        return $action instanceof Action && $action->getColor() === 'danger';
    }
}
