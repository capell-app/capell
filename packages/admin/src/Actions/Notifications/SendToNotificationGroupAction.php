<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Notifications;

use Capell\Admin\Notifications\Concerns\ChoosesNotificationChannels;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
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
     * @return int people it was sent to, or put in the queue for, by at least one channel
     */
    public function handle(Notification $notification, ?iterable $people = null): int
    {
        if (! method_exists($notification, 'notificationGroup') || ! method_exists($notification, 'onlyBy') || ! method_exists($notification, 'via')) {
            throw new InvalidArgumentException(sprintf('%s has to use %s.', $notification::class, ChoosesNotificationChannels::class));
        }

        $reached = 0;

        foreach ($people ?? ResolveAdminNotificationRecipientsAction::run($notification->notificationGroup()) as $person) {
            $sent = false;

            foreach ($notification->via($person) as $channel) {
                try {
                    Notifications::send($this->address($person, $channel, $notification), $notification->onlyBy($channel));
                    $sent = true;
                } catch (Throwable $throwable) {
                    report($throwable);
                }
            }

            $reached += $sent ? 1 : 0;
        }

        return $reached;
    }

    /**
     * The accounts of a host application may lack Laravel's Notifiable. Their email address is enough for a message
     * that goes out at once; in the queue the person has to stay known, because the right to it is asked again there.
     */
    private function address(Model $person, string $channel, Notification $notification): Model|AnonymousNotifiable
    {
        return $channel !== 'mail' || $notification instanceof ShouldQueue || method_exists($person, 'routeNotificationFor')
            ? $person
            : Notifications::route('mail', $person->getAttribute('email'));
    }
}
