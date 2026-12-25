<?php

declare(strict_types=1);

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Capell\Core\Actions\Notifications\StoreNotificationDataAsJsonAction;
use Capell\Tests\Fixtures\Models\User;
use Filament\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

it('gives a panel made by filament:install the notification bell when the person signed in can use it', function (bool $hasTable): void {
    $panel = Panel::make()->id('installed')->login();

    CapellAdminPlugin::make()->register($panel);
    if ($hasTable) {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        // What Capell does after migrations: PostgreSQL can read inside the data only as JSON.
        StoreNotificationDataAsJsonAction::run();
    }

    expect($panel->hasDatabaseNotifications())->toBeFalse();

    test()->actingAs(User::factory()->createOne());

    expect($panel->hasDatabaseNotifications())->toBe($hasTable)
        ->and($panel->getDatabaseNotificationsPollingInterval())->toBe('60s');
})->with(['with a table' => [true], 'without one' => [false]]);

it('keeps the bell a panel set up for itself', function (): void {
    $panel = Panel::make()->id('own-bell')->login()->databaseNotifications()->databaseNotificationsPolling('5s');

    CapellAdminPlugin::make()->register($panel);

    expect($panel->hasDatabaseNotifications())->toBeTrue()
        ->and($panel->getDatabaseNotificationsPollingInterval())->toBe('5s');
});
