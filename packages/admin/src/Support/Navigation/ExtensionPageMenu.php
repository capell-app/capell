<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Contracts\Diagnostics\SiteHealthSubpage;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\AbstractExtensionPage;
use Capell\Admin\Filament\Pages\ExtensionsPage;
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

    public function hides(string $page): bool
    {
        if (! is_subclass_of($page, Page::class) || $this->registry->packageNameForPage($page) === null) {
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
     *
     * @param  (Closure(string): bool)|null  $leavesOut  Other pages and resources to leave out of the copy
     */
    public function panelForMenu(Panel $panel, ?Closure $leavesOut = null): Panel
    {
        $copy = clone $panel;
        $leavesOut ??= static fn (string $screen): bool => false;
        $keepsPage = fn (string $page): bool => ! $leavesOut($page) && ! $this->hides($page);
        $keepsResource = static fn (string $resource): bool => ! $leavesOut($resource);

        foreach (['pages' => $keepsPage, 'resources' => $keepsResource] as $property => $keeps) {
            $screens = new ReflectionProperty(Panel::class, $property);
            $screens->setValue($copy, array_values(array_filter($screens->getValue($panel), $keeps)));
        }

        foreach (['pageConfigurations' => $keepsPage, 'resourceConfigurations' => $keepsResource] as $property => $keeps) {
            $configurations = new ReflectionProperty(Panel::class, $property);
            $configurations->setValue($copy, array_filter($configurations->getValue($panel), $keeps, ARRAY_FILTER_USE_KEY));
        }

        return $copy;
    }
}
