<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Filament\Support\Icons\Heroicon;
use LogicException;
use Override;
use UnitEnum;

final class WorkspaceNavigationManager extends NavigationManager
{
    private readonly MenuEntryGuard $guard;

    public function __construct()
    {
        parent::__construct();

        $this->guard = resolve(MenuEntryGuard::class);
    }

    /** @return array<NavigationGroup> */
    #[Override]
    public function get(): array
    {
        $registered = null;
        if ($this->buildsCapellMenu()) {
            if (! $this->isNavigationMounted) {
                $this->mountNavigation();
            }

            $registered = $this->navigationItems;
            $this->navigationItems = $this->guard->working($registered, drawn: true);
        }

        try {
            $groups = parent::get();

            return $registered === null ? $groups : $this->organised($groups);
        } finally {
            $this->navigationItems = $registered ?? $this->navigationItems;
        }
    }

    #[Override]
    public function mountNavigation(): void
    {
        $panel = $this->panel;

        if (! $panel->hasPlugin(CapellAdminPlugin::ID)) {
            parent::mountNavigation();

            return;
        }

        $this->panel = resolve(ExtensionPageMenu::class)->panelForMenu($panel);
        $pageKey = Filament::getCurrentPageConfigurationKey();
        $resourceKey = Filament::getCurrentResourceConfigurationKey();

        try {
            $this->registerScreens();
            $this->isNavigationMounted = true;
        } finally {
            $this->panel = $panel;
            Filament::setCurrentPageConfigurationKey($pageKey);
            Filament::setCurrentResourceConfigurationKey($resourceKey);
        }
    }

    /** What Filament's own mountNavigation() does, in its order, except that a screen that fails is left out. */
    private function registerScreens(): void
    {
        Filament::setCurrentPageConfigurationKey(null);
        Filament::setCurrentResourceConfigurationKey(null);

        foreach ($this->panel->getPages() as $page) {
            $this->guard->attempt(static fn () => $page::registerNavigationItems());
        }

        foreach ($this->panel->getPageConfigurations() as $configuration) {
            Filament::setCurrentPageConfigurationKey($configuration->getKey());
            $this->guard->attempt(static fn () => $configuration->page::registerNavigationItems());
        }

        Filament::setCurrentPageConfigurationKey(null);

        foreach ($this->panel->getResources() as $resource) {
            $this->guard->attempt(static fn () => $resource::registerNavigationItems());
        }

        foreach ($this->panel->getResourceConfigurations() as $configuration) {
            Filament::setCurrentResourceConfigurationKey($configuration->getKey());
            $this->guard->attempt(static fn () => $configuration->resource::registerNavigationItems());
        }
    }

    private function buildsCapellMenu(): bool
    {
        return $this->panel->hasPlugin(CapellAdminPlugin::ID) && ! $this->panel->hasNavigationBuilder();
    }

    /**
     * @param  array<NavigationGroup>  $groups
     * @return list<NavigationGroup>
     */
    private function organised(array $groups): array
    {
        $registeredKeys = [];
        foreach ($groups as $group) {
            foreach (collect($group->getItems()) as $item) {
                $this->collectKeys($item, $registeredKeys);
            }
        }

        // Filament drops a child when its parent uses a different group. Package
        // resources with their own access permission must remain discoverable.
        foreach ($this->getNavigationItems() as $item) {
            if (isset($registeredKeys[$item->getKey() . ':' . $item->getUrl()])) {
                continue;
            }

            if (! $item->isVisible()) {
                continue;
            }

            if ($item->getUrl() === null) {
                continue;
            }

            $label = $item->getGroup();
            $groups[] = NavigationGroup::make($label instanceof UnitEnum ? $label->name : $label)
                ->items([clone $item]);
            $this->collectKeys($item, $registeredKeys);
        }

        $groups = resolve(AdminNavigationOrganiser::class)->organise($groups);

        foreach ($groups as $group) {
            foreach (collect($group->getItems()) as $item) {
                try {
                    $item->getIcon();
                } catch (LogicException) {
                    // Another extension put its entry under one without an icon, which Filament refuses to draw.
                    $item->icon(Heroicon::OutlinedRectangleStack);
                }
            }
        }

        return $groups;
    }

    /** @param array<string, true> $keys */
    private function collectKeys(NavigationItem $item, array &$keys): void
    {
        $keys[$item->getKey() . ':' . $item->getUrl()] = true;
        foreach (collect($item->getChildItems()) as $child) {
            $this->collectKeys($child, $keys);
        }
    }
}
