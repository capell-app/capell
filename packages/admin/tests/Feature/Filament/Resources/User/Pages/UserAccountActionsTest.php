<?php

declare(strict_types=1);

use Capell\Admin\Actions\InstallImpersonationPermissionAction;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Filament\Resources\Users\Pages\ListUsers;
use Capell\Admin\Notifications\AdminLoginLinkNotification;
use Capell\Admin\Notifications\AdminPasswordResetNotification;
use Capell\Admin\Notifications\PasswordChangedNotification;
use Capell\Admin\Support\Users\UserAccountActionGuard;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Core\Support\Auth\TemporaryAdminPassword;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('user');

beforeEach(function (): void {
    test()->actingAsAdmin();
    InstallImpersonationPermissionAction::run();
    adminUser()->givePermissionTo(InstallImpersonationPermissionAction::PERMISSION_IMPERSONATE);
    Notification::fake();
});

function adminUser(): User
{
    return User::query()->findOrFail(auth()->id());
}

/**
 * An ordinary person who can open the admin, so a sign-in link may be made for them.
 *
 * @param  array<string, mixed>  $attributes
 */
function adminPanelUser(array $attributes = []): User
{
    return UserFactory::new()->createOne($attributes)->assignRole(Role::findOrCreate((string) config('filament-shield.panel_user.name', 'panel_user'), 'web'));
}

it('offers the same account actions on every row, so no row loses its menu', function (): void {
    $plain = adminPanelUser();
    $other = adminPanelUser();

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('email-sign-in-link', $plain)
        ->assertTableActionVisible('copy-sign-in-link', $plain)
        ->assertTableActionVisible('require-password-reset', $plain)
        ->assertTableActionVisible('email-sign-in-link', $other)
        ->assertTableActionVisible('require-password-reset', $other);
});

it('offers the same account actions on the details page', function (): void {
    $user = adminPanelUser();

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
        ->assertActionVisible('email-sign-in-link')
        ->assertActionVisible('copy-sign-in-link')
        ->assertActionVisible('require-password-reset');
});

it('emails a one-time sign-in link to the person and to no one else', function (): void {
    $user = adminPanelUser();

    Livewire::test(ListUsers::class)->callTableAction('email-sign-in-link', $user)->assertNotified();

    Notification::assertSentTo($user, AdminLoginLinkNotification::class);
    Notification::assertCount(1);
});

it('writes the name of whoever sent a sign-in link as words, never as a link of their own', function (): void {
    $mail = new AdminLoginLinkNotification('https://example.test/sign-in-link', '[Confirm here](https://other.example)')->toMail(adminPanelUser());

    expect(implode(' ', array_map(strval(...), $mail->introLines)))->not->toContain('](');
});

it('shows a sign-in link to copy and records that it was made', function (): void {
    $user = adminPanelUser();

    Livewire::test(ListUsers::class)
        ->mountTableAction('copy-sign-in-link', $user)
        ->assertTableActionDataSet(fn (array $data): bool => str_contains((string) $data['link'], 'token='));

    expect(Activity::query()->where('event', 'sign_in_link_copied')->where('subject_id', $user->getKey())->exists())->toBeTrue();
});

it('forces a reset: the old password stops working and the person is emailed a link', function (): void {
    $user = adminPanelUser(['password' => Hash::make('old-password')]);

    Livewire::test(ListUsers::class)->callTableAction('require-password-reset', $user)->assertNotified();

    expect(Hash::check('old-password', (string) $user->refresh()->password))->toBeFalse();
    Notification::assertSentTo($user, AdminPasswordResetNotification::class);
    Notification::assertNotSentTo($user, PasswordChangedNotification::class);
});

it('leaves the password alone and says so when the reset email cannot be sent', function (): void {
    $user = adminPanelUser(['password' => Hash::make('old-password')]);
    $before = $user->password;
    Notification::shouldReceive('send')->andThrow(new RuntimeException('mail down'));

    Livewire::test(ListUsers::class)->callTableAction('require-password-reset', $user)->assertNotified(__('capell-admin::users_list.account_actions.reset_password.failed'));

    expect($user->refresh()->password)->toBe($before);
});

it('emails someone who has signed in when their password changes', function (): void {
    $user = adminPanelUser();
    $user->forceFill([TemporaryAdminPassword::FIRST_SIGNED_IN_COLUMN => now()])->saveQuietly();

    $user->update(['password' => Hash::make('a-new-password')]);

    Notification::assertSentTo($user, PasswordChangedNotification::class);
});

it('does not email a first password chosen by someone who has never signed in', function (): void {
    $user = adminPanelUser();
    $user->forceFill([TemporaryAdminPassword::FIRST_SIGNED_IN_COLUMN => null])->saveQuietly();

    $user->update(['password' => Hash::make('first-password')]);

    Notification::assertNotSentTo($user, PasswordChangedNotification::class);
});

it('never lets someone act on their own account this way', function (): void {
    $self = adminUser();

    expect(UserAccountActionGuard::canManage($self, $self))->toBeFalse();
});

it('keeps a super admin out of reach of someone who can only edit users', function (): void {
    $superAdmin = adminUser();
    $editor = adminPanelUser();
    $editor->givePermissionTo(Permission::findOrCreate('Update:User', 'web'));
    $editor->givePermissionTo(InstallImpersonationPermissionAction::PERMISSION_IMPERSONATE);

    expect(UserAccountActionGuard::canManage($editor, $superAdmin))->toBeFalse()
        ->and(UserAccountActionGuard::canHandOverLink($editor, $superAdmin))->toBeFalse();
});
