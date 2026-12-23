<?php

declare(strict_types=1);

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Filament\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('shows the notification bell on a panel made by filament:install when the application can store notifications', function (): void {
    $panel = Panel::make()->id('installed')->login();

    CapellAdminPlugin::make()->register($panel);
    Schema::create('notifications', function (Blueprint $table): void {
        $table->uuid('id')->primary();
    });

    expect($panel->hasDatabaseNotifications())->toBeTrue()
        ->and($panel->getDatabaseNotificationsPollingInterval())->toBe('60s');
});

it('shows no bell when the application cannot store notifications', function (): void {
    $panel = Panel::make()->id('no-table')->login();

    CapellAdminPlugin::make()->register($panel);

    expect($panel->hasDatabaseNotifications())->toBeFalse();
});

it('keeps the bell a panel set up for itself', function (): void {
    $panel = Panel::make()->id('own-bell')->login()->databaseNotifications()->databaseNotificationsPolling('5s');

    CapellAdminPlugin::make()->register($panel);

    expect($panel->hasDatabaseNotifications())->toBeTrue()
        ->and($panel->getDatabaseNotificationsPollingInterval())->toBe('5s');
});
