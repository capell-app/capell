<?php

declare(strict_types=1);

use Capell\Admin\Actions\UserMenu\ResolveUserMenuItemsAction;
use Capell\Admin\Data\UserMenu\UserMenuItemData;
use Illuminate\Foundation\Auth\User;

it('lists the account menu by sort number, then by key', function (): void {
    $items = ResolveUserMenuItemsAction::run([
        new UserMenuItemData(key: 'last', label: 'Last', url: '/last', sort: 30),
        new UserMenuItemData(key: 'first', label: 'First', url: '/first', sort: 10),
        new UserMenuItemData(key: 'middle-b', label: 'Middle b', url: '/b', sort: 20),
        new UserMenuItemData(key: 'middle-a', label: 'Middle a', url: '/a', sort: 20),
    ], new User);

    expect(array_keys($items))->toBe(['first', 'middle-a', 'middle-b', 'last']);
});
