<?php

declare(strict_types=1);

namespace Acme\Inner;

use Illuminate\Notifications\Notification;

final class InnerNotification extends Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
