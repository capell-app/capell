<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Enums\SettingsSectionEnum;
use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Support\Embedded\CapellScreen;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Resources\Resource;

use function Filament\Support\original_request;

use ReflectionMethod;

/**
 * The screens in the panel's own menu that the signed-in person may open, for the admin search, and the ones that left
 * the menu while they are empty.
 * It follows the sidebar's rules, but never asks a screen for its badge: Filament works out every
 * badge while it builds the sidebar, and each one can run a query of its own.
 */
final readonly class MenuScreens
{
    public function __construct(
        private AdminNavigationOrganiser $organiser,
        private ExtensionPageMenu $extensionPages,
        private MenuEntryGuard $guard,
    ) {}

    /** @return list<NavigationItem> in sidebar order, then those the Settings screen lists, each with a label and an address */
    public function all(Panel $panel): array
    {
        if (! $panel->hasNavigation()) {
            return [];
        }

        [$groups, $listed] = $panel->hasNavigationBuilder() ? [$panel->buildNavigation(), []] : $this->arrange($panel);

        $screens = [];
        foreach ($groups as $group) {
            foreach (collect($group->getItems()) as $item) {
                array_push($screens, ...$this->withChildren($item));
            }
        }

        array_push($screens, ...array_column($listed, 1));

        return array_values(array_filter(
            $this->guard->working($screens, drawn: false),
            static fn (NavigationItem $item): bool => filled($item->getUrl()),
        ));
    }

    /**
     * The screens extensions registered that the menu leaves out. People open them from the Extensions screen, or find
     * them by name.
     *
     * @return list<NavigationItem>
     */
    public function ofExtensions(Panel $panel): array
    {
        $screens = [];

        /** @var class-string<Page> $screen */
        foreach ($panel->getPages() as $screen) {
            // An extension screen that fails drops out instead of breaking the search box.
            $this->guard->attempt(function () use ($screen, &$screens): void {
                if ($this->extensionPages->isExtensionPage($screen) && $screen::canAccess()) {
                    $screens[] = $this->item($screen);
                }
            });
        }

        return array_values(array_filter(
            $this->guard->working($screens, drawn: false),
            static fn (NavigationItem $item): bool => filled($item->getUrl()),
        ));
    }

    /**
     * Capell's screens for its one group in a host's menu, in order. The rest are on the Settings screen.
     *
     * @return list<NavigationItem>
     */
    public function inHostMenu(Panel $panel): array
    {
        $screens = [];

        foreach ($this->arrange($panel)[0] as $group) {
            foreach (collect($group->getItems()) as $item) {
                array_push($screens, ...$this->withChildren($item));
            }
        }

        return array_values(array_filter($screens, static fn (NavigationItem $item): bool => $item->isVisible() && filled($item->getUrl())));
    }

    /**
     * The screens the person reaches from the Settings screen, each with its heading. None when the
     * panel has a menu of its owner's own making.
     *
     * @return list<array{SettingsSectionEnum, NavigationItem}>
     */
    public function onSettingsScreen(Panel $panel): array
    {
        if (! $panel->hasNavigation() || $panel->hasNavigationBuilder()) {
            return [];
        }

        return array_values(array_filter(
            $this->arrange($panel)[1],
            static fn (array $listed): bool => filled($listed[1]->getUrl()),
        ));
    }

    /** @return array{list<NavigationGroup>, list<array{SettingsSectionEnum, NavigationItem}>} */
    private function arrange(Panel $panel): array
    {
        return $this->organiser->arrange([NavigationGroup::make()->items($this->items($panel))]);
    }

    /** @return list<NavigationItem> */
    private function withChildren(NavigationItem $item): array
    {
        $screens = [$item];

        foreach (collect($item->getChildItems()) as $child) {
            $screens[] = $child;
        }

        return $screens;
    }

    /** @return list<NavigationItem> */
    private function items(Panel $panel): array
    {
        $plugin = $panel->hasPlugin(CapellAdminPlugin::ID) ? $panel->getPlugin(CapellAdminPlugin::ID) : null;
        $isGuest = $plugin instanceof CapellAdminPlugin && $plugin->isEmbedded();
        $items = $isGuest ? [] : $panel->getNavigationItems();

        /** @var class-string<Page>|class-string<resource> $screen */
        foreach ([...$panel->getPages(), ...$panel->getResources()] as $screen) {
            // The host's own screens have their place in the host's menu.
            if ($isGuest && ! CapellScreen::isCapellClass($screen)) {
                continue;
            }

            // A package screen that fails drops out instead of breaking the search box.
            $this->guard->attempt(function () use ($screen, &$items): void {
                if ($this->isInMenu($screen)) {
                    array_push($items, ...$this->itemsFor($screen));
                }
            });
        }

        return $this->guard->working($items, drawn: false);
    }

    /**
     * The checks Filament makes in registerNavigationItems() before it lists a screen. A screen that is only out of the
     * menu because it is empty is still found, so somebody looking for it can open it.
     *
     * @param  class-string<Page>|class-string<resource>  $screen
     */
    private function isInMenu(string $screen): bool
    {
        if (filled($screen::getCluster()) || $this->extensionPages->hides($screen)) {
            return false;
        }

        $listed = is_a($screen, FoundWhileOutOfMenu::class, true) ? $screen::belongsInMenu() : $screen::shouldRegisterNavigation();

        if (! $listed) {
            return false;
        }

        if (is_subclass_of($screen, Resource::class) && ($screen::getParentResourceRegistration() !== null || ! $screen::hasPage('index'))) {
            return false;
        }

        return $screen::canAccess();
    }

    /**
     * @param  class-string<Page>|class-string<resource>  $screen
     * @return array<NavigationItem>
     */
    private function itemsFor(string $screen): array
    {
        $describedBy = new ReflectionMethod($screen, 'getNavigationItems')->getDeclaringClass()->getName();

        // A screen that writes its own menu items is the only one that knows what they are.
        return in_array($describedBy, [Page::class, Resource::class], true)
            ? [$this->item($screen)]
            : $screen::getNavigationItems();
    }

    /** @param  class-string<Page>|class-string<resource>  $screen */
    private function item(string $screen): NavigationItem
    {
        return NavigationItem::make($screen::getNavigationLabel())
            ->key($screen)
            ->group($screen::getNavigationGroup())
            ->parentItem($screen::getNavigationParentItem())
            ->sort($screen::getNavigationSort())
            ->isActiveWhen(static fn (): bool => original_request()->routeIs($screen::getNavigationItemActiveRoutePattern()))
            ->url($screen::getNavigationUrl());
    }
}
