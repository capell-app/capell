<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Filament\Resources\Users\Widgets\UserStatsWidget;
use Capell\Admin\Notifications\EnableTwoFactorReminderNotification;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

function addTwoFactorColumn(): void
{
    if (! Schema::hasColumn('users', 'app_authentication_secret')) {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('app_authentication_secret')->nullable();
        });
    }
}

function inviteUser(User $user): void
{
    DB::table(InvitationPasswordBroker::table())->insert([
        'email' => $user->email,
        'token' => 'hashed-token-' . $user->getKey(),
        'created_at' => now(),
    ]);
}

/** @return array<string, string> tile label => value */
function userTiles(): array
{
    $instance = Livewire::test(UserStatsWidget::class)->instance();
    assert($instance instanceof UserStatsWidget);

    $tiles = [];

    foreach ((array) new ReflectionMethod($instance, 'getStats')->invoke($instance) as $stat) {
        assert($stat instanceof Stat);
        $label = $stat->getLabel();
        $value = $stat->getValue();
        $tiles[is_string($label) ? $label : ''] = is_scalar($value) ? (string) $value : '';
    }

    return $tiles;
}

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('counts super admins, editors, pending invites and people without two-factor', function (): void {
    addTwoFactorColumn();
    // The signed-in admin from beforeEach has no secret.
    test()->createUserWithRole('super_admin', ['app_authentication_secret' => 'secret']);
    Role::findOrCreate((string) config('capell.roles.editor', 'editor'), 'web');
    test()->createUserWithRole('editor');
    test()->createUserWithRole('editor', ['app_authentication_secret' => 'secret']);
    test()->createUserWithRole('editor', ['app_authentication_secret' => 'secret']);
    inviteUser(test()->createUser(['app_authentication_secret' => 'secret']));

    $withoutTwoFactor = User::query()->whereNull('app_authentication_secret')->count();

    expect(userTiles())->toBe([
        'Super Admin' => '2',
        'Editor' => '3',
        'Pending invites' => '1',
        'Two-factor off' => (string) $withoutTwoFactor,
    ]);
});

it('leaves out the two-factor tile and action when the users table stores no two-factor secret', function (): void {
    expect(Schema::hasColumn('users', 'app_authentication_secret'))->toBeFalse()
        ->and(userTiles())->toHaveKeys(['Super Admin', 'Editor', 'Pending invites'])
        ->not->toHaveKey('Two-factor off');

    Livewire::test(ListUsers::class)
        ->assertTableBulkActionDoesNotExist('ask-to-enable-two-factor');
})->skip(fn (): bool => Schema::hasColumn('users', 'app_authentication_secret'), 'The test users table already has a two-factor column.');

it('shows only the people each tile counts when its filter is applied', function (): void {
    addTwoFactorColumn();
    $invited = test()->createUser();
    inviteUser($invited);
    $secured = test()->createUserWithRole('super_admin', ['app_authentication_secret' => 'secret']);
    $unsecured = test()->createUserWithRole('super_admin');

    Livewire::test(ListUsers::class)
        ->assertSeeLivewire(UserStatsWidget::class)
        ->filterTable('status', 'invited')
        ->assertCanSeeTableRecords([$invited])
        ->assertCanNotSeeTableRecords([$secured, $unsecured])
        ->removeTableFilters()
        ->filterTable('two_factor', false)
        ->assertCanSeeTableRecords([$unsecured, $invited])
        ->assertCanNotSeeTableRecords([$secured]);
});

it('emails a two-factor request only to accepted people who do not use it yet', function (): void {
    addTwoFactorColumn();
    Notification::fake();

    $unsecured = test()->createUserWithRole('super_admin');
    $secured = test()->createUserWithRole('super_admin', ['app_authentication_secret' => 'secret']);
    $invited = test()->createUser();
    inviteUser($invited);

    Livewire::test(ListUsers::class)
        ->callTableBulkAction('ask-to-enable-two-factor', [$unsecured, $secured, $invited])
        ->assertHasNoTableBulkActionErrors()
        ->assertNotified('1 email sent');

    Notification::assertSentTo($unsecured, EnableTwoFactorReminderNotification::class);
    Notification::assertNotSentTo([$secured, $invited], EnableTwoFactorReminderNotification::class);
});

it('records the last sign-in without touching the account', function (): void {
    $user = test()->createUser();
    $updatedAt = $user->updated_at?->toDateTimeString();

    $this->travel(5)->minutes();
    event(new Login('web', $user, false));

    $user->refresh();

    expect($user->getAttribute('last_signed_in_at'))->not->toBeNull()
        ->and($user->updated_at?->toDateTimeString())->toBe($updatedAt);
});
