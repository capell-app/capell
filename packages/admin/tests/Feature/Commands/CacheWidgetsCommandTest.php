<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;

beforeEach(function (): void {
    CapellAdmin::clearCachedWidgets();
});

afterEach(function (): void {
    CapellAdmin::clearCachedWidgets();
});

it('writes the widget cache', function (): void {
    expect(CapellAdmin::getWidgetCachePath())->not->toBeFile();

    artisanCommand('capell:admin-cache-widgets')
        ->assertExitCode(0);

    expect(CapellAdmin::getWidgetCachePath())->toBeFile()
        ->and(require CapellAdmin::getWidgetCachePath())->toBeArray();
});
