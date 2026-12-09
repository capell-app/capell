<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Livewire\DatabaseNotifications;
use Filament\Notifications\Notification;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class);

/** The table Laravel's notifications:table migration creates, which capell:install adds to an app. */
function createNotificationsTable(): void
{
    Schema::create('notifications', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('type');
        $table->morphs('notifiable');
        $table->text('data');
        $table->timestamp('read_at')->nullable();
        $table->timestamps();
    });
}

it('shows the notification bell in the admin, with a package alert sent to the admin', function (): void {
    createNotificationsTable();
    test()->actingAsAdmin();
    Site::factory()->createOne();

    $admin = auth()->user();
    throw_unless($admin instanceof User, RuntimeException::class, 'Expected a signed-in admin.');

    Notification::make()->title('The site sent a new kind of message')->sendToDatabase($admin);

    $html = (string) get(CapellDashboard::getUrl())->assertOk()->getContent();

    expect($html)->toContain('database-notifications');

    // Opening the bell lists the alert.
    Livewire::test(DatabaseNotifications::class)
        ->set('isOpen', true)
        ->assertSee('The site sent a new kind of message');
});

it('keeps the admin working with no bell when the app has no notifications table', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    expect(Schema::hasTable('notifications'))->toBeFalse();

    $html = (string) get(CapellDashboard::getUrl())->assertOk()->getContent();

    expect($html)->not->toContain('database-notifications');
});
