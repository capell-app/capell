<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Notifications\AdminPasswordResetNotification;
use Capell\Admin\Support\Auth\AccountLinkAddress;
use Capell\Admin\Support\Users\AccountEmail;
use Capell\Admin\Support\Users\UserAccountActionGuard;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Makes the person choose a new password: their old one stops working at once (and so does any sign-in
 * link already sent), and they are emailed a link to choose another. The password is replaced without
 * the usual "password changed" email, because the reset email already says so; choosing the new one
 * sends the normal confirmation.
 */
final class RequireUserPasswordResetAction
{
    use AsFake;
    use AsObject;

    public function handle(Authenticatable $user, Authenticatable $actor): void
    {
        throw_unless(UserAccountActionGuard::canManage($actor, $user), AuthorizationException::class);
        throw_unless($user instanceof Model && $user instanceof CanResetPassword && filled($user->getAttribute('email')), RuntimeException::class, 'This person cannot be sent a password reset.');

        $token = Password::broker(Filament::getAuthPasswordBroker())->createToken($user);

        // Email first: if mail fails, the person keeps the password they have. The reset token does not
        // depend on the password hash, so the link still works once the old password is replaced.
        $user->notify(new AdminPasswordResetNotification(
            resolve(AccountLinkAddress::class)->trusted(Filament::getResetPasswordUrl($token, $user)),
        )->locale(AccountEmail::locale($user)));

        $user->forceFill(['password' => Hash::make(Str::random(64))])->saveQuietly();

        if ($actor instanceof Model) {
            activity('support')
                ->event('password_reset_forced')
                ->causedBy($actor)
                ->performedOn($user)
                ->log((string) __('capell-admin::users_list.account_actions.reset_password.logged'));
        }
    }
}
