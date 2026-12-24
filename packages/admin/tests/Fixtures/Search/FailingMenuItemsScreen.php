<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Search;

use Filament\Navigation\NavigationItem;
use Override;
use RuntimeException;

/** Writes one good menu item, and one for each thing the menu asks an item that can fail when it is asked. */
final class FailingMenuItemsScreen extends PackageScreen
{
    /** @return array<NavigationItem> */
    #[Override]
    public static function getNavigationItems(): array
    {
        $fails = static fn (): never => throw new RuntimeException('Menu item failed');
        $item = static fn (string $name): NavigationItem => NavigationItem::make($name)->key(str($name)->slug()->toString())->url('/admin/' . str($name)->slug());

        return [
            $item('Working item'),
            $item('Broken visible')->visible($fails),
            $item('Broken label')->label($fails),
            $item('Broken group')->group($fails),
            $item('Broken parent')->parentItem($fails),
            $item('Broken order')->sort($fails),
            $item('Broken address')->url($fails),
            $item('Broken icon')->icon($fails),
            $item('Broken active')->activeWhen($fails),
            $item('Broken badge')->badge($fails),
        ];
    }
}
