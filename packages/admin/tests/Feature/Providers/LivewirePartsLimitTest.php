<?php

declare(strict_types=1);

use Capell\Admin\Providers\AdminServiceProvider;

it('takes a dashboard with many parts in one request where a published config still has the old default', function (mixed $configured, mixed $expected): void {
    config()->set('livewire.payload.max_components', $configured);

    // Booted again, as the next request of a site with that config does.
    $provider = new AdminServiceProvider(app());
    new ReflectionMethod($provider, 'bootPackage')->invoke($provider);

    expect(config('livewire.payload.max_components'))->toBe($expected);
})->with([
    'the old default' => [20, 200],
    'the old default from the environment' => ['20', 200],
    'a number the site chose' => [50, 50],
    'no limit' => [null, null],
]);
