<?php

declare(strict_types=1);

namespace Capell\Admin\Listeners;

use Capell\Admin\Notifications\PasswordChangedNotification;
use Capell\Admin\Support\Users\AccountEmail;
use Capell\Core\Support\Auth\TemporaryAdminPassword;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Emails a person when their password changes, whoever changed it: themselves, an administrator or a
 * reset link. Choosing a first password after an invitation is not news, so someone who has never
 * signed in is not emailed. A mail failure never stops the password being saved.
 */
final class SendPasswordChangedNotification
{
    public function handle(mixed $user): void
    {
        if (! $user instanceof Model || ! $user->wasChanged('password') || ! method_exists($user, 'notify')) {
            return;
        }

        if (blank($user->getAttribute('email')) || ! resolve(TemporaryAdminPassword::class)->hasSignedIn($user)) {
            return;
        }

        try {
            $user->notify(new PasswordChangedNotification()->locale(AccountEmail::locale($user)));
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
