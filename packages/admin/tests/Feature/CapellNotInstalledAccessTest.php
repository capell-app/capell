<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\CapellDashboard;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\get;

it('shows signed-in admin users the install command before Capell is installed', function (): void {
    test()->actingAsAdmin();

    Schema::partialMock()
        ->shouldReceive('hasTable')
        ->with('sites')
        ->andReturnFalse();

    get(CapellDashboard::getUrl())
        ->assertServiceUnavailable()
        ->assertSee(__('capell-admin::message.not_installed_heading'))
        ->assertSee('php artisan capell:install')
        ->assertDontSee('/install"', false);
});

it('opens the dashboard once Capell is installed', function (): void {
    test()->actingAsAdmin();

    get(CapellDashboard::getUrl())
        ->assertSuccessful()
        ->assertDontSee(__('capell-admin::message.not_installed_heading'));
});
