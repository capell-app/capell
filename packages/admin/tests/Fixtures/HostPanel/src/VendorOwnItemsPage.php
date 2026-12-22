<?php

declare(strict_types=1);

namespace Acme\HostPanel;

use Filament\Navigation\NavigationItem;
use Override;

/** A package's page that writes its own menu item, under a key that is not its class name. */
final class VendorOwnItemsPage extends VendorToolsPage
{
    /** @return array<NavigationItem> */
    #[Override]
    public static function getNavigationItems(): array
    {
        return [NavigationItem::make(self::getNavigationLabel())->key('vendor-own-items')->url(self::getNavigationUrl())];
    }
}
