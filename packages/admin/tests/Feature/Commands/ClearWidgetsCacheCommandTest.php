<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;

afterEach(function (): void {
    CapellAdmin::clearCachedWidgets();
});

it('removes the widget cache', function (): void {
    CapellAdmin::cacheWidgets();

    expect(CapellAdmin::getWidgetCachePath())->toBeFile();

    artisanCommand('capell:admin-clear-widgets-cache')
        ->assertExitCode(0);

    expect(CapellAdmin::getWidgetCachePath())->not->toBeFile();
});
