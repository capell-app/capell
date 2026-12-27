<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;

afterEach(function (): void {
    CapellAdmin::clearCachedConfigurators();
});

it('removes the configurator cache', function (): void {
    CapellAdmin::cacheConfigurators();

    expect(CapellAdmin::getConfiguratorCachePath())->toBeFile();

    artisanCommand('capell:admin-clear-configurators-cache')
        ->assertExitCode(0);

    expect(CapellAdmin::getConfiguratorCachePath())->not->toBeFile();
});
