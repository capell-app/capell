<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;

it('offers Get help in the user menu, opening GitHub Discussions', function (): void {
    $definition = CapellAdmin::getUserMenuItemDefinitions()['get-help'] ?? throw new RuntimeException('The get-help item is not registered.');

    expect($definition->url)->toBe('https://github.com/capell-app/capell/discussions')
        ->and($definition->visible)->toBeTrue()
        ->and(__('capell-admin::dashboard.get_help_menu_item'))->toBe('Get help');
});
