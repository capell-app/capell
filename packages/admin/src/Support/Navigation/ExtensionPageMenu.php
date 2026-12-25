<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Contracts\Diagnostics\SiteHealthSubpage;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\AbstractExtensionPage;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Embedded\CapellScreen;
use Capell\Admin\Support\Extensions\ExtensionPageRegistry;
use Closure;
use Filament\Clusters\Cluster;
use Filament\Pages\Page;
use Filament\Panel;
use ReflectionProperty;

/**
 * Keeps registered extension pages out of the menu: people reach them from the Extensions screen.
 *
 * It never writes a page's $shouldRegisterNavigation. A page that does not declare that property
 * shares Filament's with every other such page, the host application's own pages included.
 */
final readonly class ExtensionPageMenu
{
    public function __construct(private ExtensionPageRegistry $registry) {}

    public function isExtensionPage(string $page): bool
    {
        return is_subclass_of($page, Page::class) && $this->registry->packageNameForPage($page) !== null;
    }

    public function hides(string $page): bool
    {
        if (! $this->isExtensionPage($page)) {
            return false;
        }

        // A page that takes a Core screen's place in the menu has to be in it, or the Core screen would show instead.
        if (in_array($page, CapellAdmin::getNavigationReplacements(), true)) {
            return false;
        }

        // These decide for themselves: a cluster is the parent of its resources' navigation, a Site
        // Health subpage is listed beneath Site Health, and an AbstractExtensionPage hides itself.
        if ($page === ExtensionsPage::class
            || is_subclass_of($page, AbstractExtensionPage::class)
            || is_subclass_of($page, Cluster::class)
            || is_subclass_of($page, SiteHealthSubpage::class)) {
            return false;
        }

        // A page inside a cluster is a tab in the cluster's own navigation, never a sidebar item.
        return blank($page::getCluster());
    }

    /**
     * A copy of the panel for building its menu, without the pages kept out of it. The panel itself
     * keeps them, so their routes and access are unchanged.
     */
    public function panelForMenu(Panel $panel): Panel
    {
        return $this->copyWithout($panel, $this->hides(...), ['page']);
    }

    /**
     * A copy of a host's panel for building the host's own menu, without Capell's screens. They are listed in one
     * group of their own (see EmbeddedMenu), so none is asked here whether it opens, for the host's people least of all.
     */
    public function panelForHostMenu(Panel $panel): Panel
    {
        return $this->copyWithout($panel, fn (string $screen): bool => CapellScreen::isCapellClass($screen) || $this->hides($screen), ['page', 'resource']);
    }

    /**
     * @param  Closure(string): bool  $leavesOut
     * @param  list<'page'|'resource'>  $kinds
     */
    private function copyWithout(Panel $panel, Closure $leavesOut, array $kinds): Panel
    {
        $copy = clone $panel;

        foreach ($kinds as $kind) {
            $screens = new ReflectionProperty(Panel::class, $kind . 's');
            $screens->setValue($copy, array_values(array_filter($screens->getValue($panel), static fn (string $screen): bool => ! $leavesOut($screen))));

            $configurations = new ReflectionProperty(Panel::class, $kind . 'Configurations');
            $configurations->setValue($copy, array_filter($configurations->getValue($panel), static fn (string $screen): bool => ! $leavesOut($screen), ARRAY_FILTER_USE_KEY));
        }

        return $copy;
    }
}
