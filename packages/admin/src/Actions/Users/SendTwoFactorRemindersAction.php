<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Data\Users\TwoFactorReminderResultData;
use Capell\Admin\Enums\UserAccountStatus;
use Capell\Admin\Notifications\EnableTwoFactorReminderNotification;
use Capell\Admin\Support\Users\UserListState;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\RoutesNotifications;
use Illuminate\Support\Facades\Notification;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Queues a request to turn on two-factor sign-in for each chosen person who
 * has not done so. People who already use it, who have not accepted their
 * invitation yet, or who have no email address are skipped and counted.
 */
final class SendTwoFactorRemindersAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  iterable<Model>  $users
     */
    public function handle(iterable $users, Authenticatable $requester, string $settingsUrl): TwoFactorReminderResultData
    {
        $pendingEmails = UserListState::pendingInvitationEmails();
        $notification = new EnableTwoFactorReminderNotification(
            requesterName: (string) ($requester instanceof Model ? $requester->getAttribute('name') : ''),
            siteName: (string) config('app.name'),
            settingsUrl: $settingsUrl,
        );

        $sent = 0;
        $alreadyOn = 0;
        $skipped = 0;

        foreach ($users as $user) {
            if (UserListState::hasTwoFactor($user)) {
                $alreadyOn++;

                continue;
            }

            if (
                ! in_array(RoutesNotifications::class, class_uses_recursive($user), true)
                || blank($user->getAttribute('email'))
                || UserListState::statusFor($user, $pendingEmails) === UserAccountStatus::Invited
            ) {
                $skipped++;

                continue;
            }

            Notification::send($user, $notification);
            $sent++;
        }

        return new TwoFactorReminderResultData(sent: $sent, alreadyOn: $alreadyOn, skipped: $skipped);
    }
}
