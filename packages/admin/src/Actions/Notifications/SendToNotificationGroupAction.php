<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Notifications;

use Capell\Admin\Notifications\Concerns\ChoosesNotificationChannels;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Sends a notification to everybody its group reaches. Each person and each channel is sent by itself, so one that
 * fails stops no other, even on a site whose queue runs at once.
 */
final class SendToNotificationGroupAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  Notification  $notification  one that uses {@see ChoosesNotificationChannels}
     * @param  iterable<Model>|null  $people  whom to tell instead of the whole group; what each of them chose still counts
     */
    public function handle(Notification $notification, ?iterable $people = null): void
    {
        if (! method_exists($notification, 'notificationGroup') || ! method_exists($notification, 'onlyBy') || ! method_exists($notification, 'via')) {
            throw new InvalidArgumentException(sprintf('%s has to use %s.', $notification::class, ChoosesNotificationChannels::class));
        }

        foreach ($people ?? ResolveAdminNotificationRecipientsAction::run($notification->notificationGroup()) as $person) {
            foreach ($notification->via($person) as $channel) {
                try {
                    Notifications::send($person, $notification->onlyBy($channel));
                } catch (Throwable $throwable) {
                    report($throwable);
                }
            }
        }
    }
}
