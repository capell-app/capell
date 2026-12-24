<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Admin\Support\Embedded\CapellScreen;
use Closure;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Override;
use UnitEnum;

/**
 * Wraps the host's navigation manager in a panel Capell is embedded in. Everything passes
 * through unchanged except the items Capell's own resources and pages register for
 * themselves: those are dropped, and Capell's screens are listed as ordinary items under
 * one group instead (see EmbeddedMenu). A package's registered extension pages are left out too,
 * as they are in Capell's own panel. The host's items, groups and order are left as they are.
 */
final class EmbeddedNavigationManager extends NavigationManager
{
    public const string ITEM_KEY_PREFIX = 'capell-embedded:';

    private bool $hasCapellsGroup = false;

    /** The parent constructor is skipped: every call goes to the host's manager. */
    public function __construct(private readonly NavigationManager $host) {}

    /** @return array<NavigationGroup> */
    #[Override]
    public function get(): array
    {
        $this->addCapellsGroup();

        return $this->withoutCapellsScreens($this->host->get(...));
    }

    #[Override]
    public function mountNavigation(): void
    {
        $this->withoutCapellsScreens($this->host->mountNavigation(...));
    }

    /** @param array<string|int, NavigationGroup|string>|class-string<UnitEnum>  $groups */
    #[Override]
    public function navigationGroups(array|string $groups): static
    {
        $this->host->navigationGroups($groups);

        return $this;
    }

    /** @param array<NavigationItem>  $items */
    #[Override]
    public function navigationItems(array $items): static
    {
        $this->host->navigationItems(array_values(array_filter(
            $items,
            static fn (NavigationItem $item): bool => ! CapellScreen::isCapellClass($item->getKey()),
        )));

        return $this;
    }

    /** @return array<string|int, NavigationGroup|string> */
    #[Override]
    public function getNavigationGroups(): array
    {
        return $this->host->getNavigationGroups();
    }

    /** @return array<NavigationItem> */
    #[Override]
    public function getNavigationItems(): array
    {
        return $this->host->getNavigationItems();
    }

    /** Once, when the menu is first built, because which screens it holds depends on who is signed in. */
    private function addCapellsGroup(): void
    {
        if ($this->hasCapellsGroup || ! isset($this->host->panel) || $this->host->panel->hasNavigationBuilder()) {
            return;
        }

        $this->hasCapellsGroup = true;
        $panel = $this->host->panel;
        $plugin = $panel->hasPlugin(CapellAdminPlugin::ID) ? $panel->getPlugin(CapellAdminPlugin::ID) : null;

        if ($plugin instanceof CapellAdminPlugin) {
            $this->host->navigationItems(resolve(EmbeddedMenu::class)->items($panel, $plugin->getEmbeddedNavigationGroup()));
        }
    }

    /**
     * The host's manager reads the screens from its panel, so it is given a copy without Capell's and without
     * the extension pages while it builds the menu.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $build
     * @return TResult
     */
    private function withoutCapellsScreens(Closure $build): mixed
    {
        // A host's own wrapper may hold no panel of its own.
        if (! isset($this->host->panel)) {
            return $build();
        }

        $panel = $this->host->panel;
        $this->host->panel = resolve(ExtensionPageMenu::class)->panelForHostMenu($panel);

        try {
            return $build();
        } finally {
            $this->host->panel = $panel;
        }
    }
}
