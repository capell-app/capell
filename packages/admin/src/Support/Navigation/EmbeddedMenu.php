<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Support\Embedded\CapellScreen;
use Capell\Admin\Support\Embedded\EmbeddedSiteScope;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Resources\Resource;
use Throwable;
use UnitEnum;

/**
 * Capell's one group in a host's menu: the screens the signed-in person may open and uses in a normal week, an
 * extension's own among them. Everything else is one click further, on Capell's Settings screen.
 */
final readonly class EmbeddedMenu
{
    public function __construct(private MenuScreens $screens, private MenuEntryGuard $guard) {}

    /** @return list<NavigationItem> */
    public function items(Panel $panel, string|UnitEnum $group): array
    {
        // The host's own people pay for none of this.
        if (! CapellScreen::isFor(auth()->user())) {
            return [];
        }

        try {
            // Host screens set no site scope, so somebody given a role on one site is asked about in that site.
            $screens = EmbeddedSiteScope::run(fn (): array => $this->screens->inHostMenu($panel));
        } catch (Throwable $throwable) {
            // This runs on every page of the application's panel, which must open whatever goes wrong here.
            report($throwable);

            return [];
        }

        $links = [];

        foreach ($screens as $position => $item) {
            $this->guard->attempt(function () use ($item, $group, $position, &$links): void {
                $links[] = $this->inGroup($item, $group, $position + 1);
            });
        }

        return $links;
    }

    private function inGroup(NavigationItem $item, string|UnitEnum $group, int $sort): NavigationItem
    {
        $screen = $item->getKey();
        $link = (clone $item)
            ->key(EmbeddedNavigationManager::ITEM_KEY_PREFIX . $screen)
            ->group($group)
            ->parentItem(null)
            ->childItems([])
            ->sort($sort);

        if (! is_subclass_of($screen, Page::class) && ! is_subclass_of($screen, Resource::class)) {
            return $link;
        }

        return $link
            ->icon($screen::getNavigationIcon())
            ->activeIcon($screen::getActiveNavigationIcon());
    }
}
