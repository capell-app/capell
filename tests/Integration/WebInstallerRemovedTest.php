<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\get;

it('serves no browser installer at /install once Capell is installed', function (): void {
    expect(Schema::hasTable('sites'))->toBeTrue();

    get('/install')->assertNotFound();
});

it('serves no browser installer at /install before Capell is installed', function (): void {
    Schema::partialMock()
        ->shouldReceive('hasTable')
        ->with('sites')
        ->andReturnFalse();

    get('/install')->assertNotFound();
});

it('registers no installer package, provider or route', function (): void {
    $installerProviders = array_filter(
        array_keys(app()->getLoadedProviders()),
        static fn (string $provider): bool => str_starts_with($provider, 'Capell\\Installer\\'),
    );

    expect($installerProviders)->toBe([])
        ->and(CapellCore::hasPackage('capell-app/installer'))->toBeFalse()
        ->and(Route::has('capell-installer.show'))->toBeFalse()
        ->and(collect(Route::getRoutes()->getRoutes())->map->uri()->filter(
            static fn (string $uri): bool => $uri === 'install' || str_starts_with($uri, 'install/'),
        )->all())->toBe([]);
});
