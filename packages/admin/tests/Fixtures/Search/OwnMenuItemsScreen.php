<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Filament\Navigation\NavigationItem;
use Override;

/** Writes its own menu items. */
final class OwnMenuItemsScreen extends PackageScreen
{
    /** @return array<NavigationItem> */
    #[Override]
    public static function getNavigationItems(): array
    {
        return [
            NavigationItem::make('Barn bookings')->key('barn-bookings')->url('/admin/barn-bookings'),
            NavigationItem::make('Secret bookings')->key('secret-bookings')->url('/admin/secret-bookings')->visible(false),
        ];
    }
}
