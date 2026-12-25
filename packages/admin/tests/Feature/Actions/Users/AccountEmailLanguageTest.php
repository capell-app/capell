<?php

declare(strict_types=1);

use Capell\Admin\Actions\Users\EmailUserSignInLinkAction;
use Capell\Admin\Actions\Users\RequireUserPasswordResetAction;
use Capell\Admin\Notifications\AdminLoginLinkNotification;
use Capell\Admin\Notifications\AdminPasswordResetNotification;
use Capell\Admin\Notifications\PasswordChangedNotification;
use Capell\Admin\Support\Users\AccountEmail;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class)->group('user');

it('writes to somebody who chose no language in the language of the site, not of the person at work', function (): void {
    test()->actingAsAdmin();
    $sender = User::query()->findOrFail(auth()->id());
    $reader = UserFactory::new()->createOne()->assignRole(Role::findOrCreate((string) config('filament-shield.panel_user.name', 'panel_user'), 'web'));
    Notification::fake();
    // As the admin does for the person at work; Laravel writes it over `app.locale` too.
    app()->setLocale('de');

    EmailUserSignInLinkAction::run($reader, $sender);
    RequireUserPasswordResetAction::run($reader, $sender);
    $reader->forceFill(['password' => Hash::make('another-long-password')])->save();

    expect(AccountEmail::locale($reader))->toBe('en');

    foreach ([AdminLoginLinkNotification::class, AdminPasswordResetNotification::class, PasswordChangedNotification::class] as $email) {
        Notification::assertSentTo($reader, $email, fn (object $notification, array $channels, object $notifiable, ?string $locale): bool => $locale === 'en');
    }
});
