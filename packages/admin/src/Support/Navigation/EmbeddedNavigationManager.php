<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Navigation;

use Capell\Admin\Support\Embedded\CapellScreen;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Override;
use UnitEnum;

/**
 * Wraps the host's navigation manager in a panel Capell is embedded in. Everything passes
 * through unchanged except the items Capell's own resources and pages register for
 * themselves: those are dropped, because the plugin lists Capell's screens as ordinary
 * items under one group instead. The host's items, groups and order are left as they are.
 */
final class EmbeddedNavigationManager extends NavigationManager
{
    public const string ITEM_KEY_PREFIX = 'capell-embedded:';

    /** The parent constructor is skipped: every call goes to the host's manager. */
    public function __construct(private readonly NavigationManager $host) {}

    /** @return array<NavigationGroup> */
    #[Override]
    public function get(): array
    {
        return $this->host->get();
    }

    #[Override]
    public function mountNavigation(): void
    {
        $this->host->mountNavigation();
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
}
