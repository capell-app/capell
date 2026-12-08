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
 * can sign in to the admin and has not turned it on. People who already use
 * it are counted apart; people still to accept an invitation, people with no
 * admin access and accounts with no email address are skipped.
 */
final class SendTwoFactorRemindersAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  iterable<Model>  $users
     */
    public function handle(iterable $users, Authenticatable $requester, string $url, bool $linksToProfile): TwoFactorReminderResultData
    {
        $pendingEmails = UserListState::pendingInvitationEmails();
        $adminAccessIds = null;
        $adminAccessRead = false;
        $notification = new EnableTwoFactorReminderNotification(
            requesterName: (string) ($requester instanceof Model ? $requester->getAttribute('name') : ''),
            siteName: (string) config('app.name'),
            url: $url,
            linksToProfile: $linksToProfile,
        );

        $sent = 0;
        $alreadyOn = 0;
        $skipped = 0;

        foreach ($users as $user) {
            if (UserListState::hasTwoFactor($user)) {
                $alreadyOn++;

                continue;
            }

            if (! $adminAccessRead) {
                $adminAccessIds = UserListState::adminAccessUserIds($user);
                $adminAccessRead = true;
            }

            if (
                ! in_array(RoutesNotifications::class, class_uses_recursive($user), true)
                || blank($user->getAttribute('email'))
                || UserListState::statusFor($user, $pendingEmails, $adminAccessIds) !== UserAccountStatus::Active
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
