<?php

declare(strict_types=1);

namespace Capell\Admin\Notifications;

use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\SlackMessage;

/** What "Send a test" sends, to see whether a channel works. */
final class ChannelTestNotification extends Notification
{
    public function toSlack(object $notifiable): SlackMessage
    {
        return (new SlackMessage)->text((string) __('capell-admin::notification_settings.test_message', [
            'site' => (string) config('app.name'),
        ]));
    }
}
