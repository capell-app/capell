<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Closure;
use Filament\Navigation\NavigationItem;
use Throwable;

/**
 * The menu is on every admin screen, Extensions included. An extension whose menu entry fails would lock everybody out
 * of the admin, and out of the one screen where it can be removed. So an entry that fails is left out and reported.
 */
final class MenuEntryGuard
{
    /** @param  Closure(): mixed  $addEntry */
    public function attempt(Closure $addEntry): void
    {
        try {
            $addEntry();
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    /**
     * The items a menu can show, as copies, each asked beforehand for everything the menu will ask of it.
     *
     * @param  iterable<NavigationItem>  $items
     * @param  bool  $drawn  Whether they are drawn in the sidebar. The admin search never shows a badge, and a badge can run a query.
     * @return list<NavigationItem>
     */
    public function working(iterable $items, bool $drawn): array
    {
        $working = [];

        foreach ($items as $item) {
            $this->attempt(function () use ($item, $drawn, &$working): void {
                if (! $item->isVisible()) {
                    return;
                }

                $working[] = $this->asked(clone $item, $drawn);
            });
        }

        return $working;
    }

    private function asked(NavigationItem $item, bool $drawn): NavigationItem
    {
        $item->getKey();
        $item->getLabel();
        $item->getGroup();
        $item->getParentItem();
        $item->getSort();
        $item->getUrl();

        $children = collect($item->getChildItems())->all();
        $item->childItems([]);

        if ($drawn) {
            $item->getIcon();
            $item->getActiveIcon();
            $item->isActive();
            $item->shouldOpenUrlInNewTab();
            // Kept, so a badge that runs a query runs it once.
            $badge = $item->getBadge();
            $item->badge($badge, $item->getBadgeColor($badge))->badgeTooltip($item->getBadgeTooltip($badge));
        }

        return $item->childItems($this->working($children, $drawn));
    }
}
