<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Core\Support\Media\MediaRestoredWithOwner;
use Filament\Notifications\Notification;

/** Says in the message after a restore how many photos came back from the trash with the record. */
final class RestoredPhotosMessage
{
    public static function addTo(Notification $notification): Notification
    {
        $count = resolve(MediaRestoredWithOwner::class)->take();

        if ($count === 0) {
            return $notification;
        }

        $line = trans_choice('capell-admin::message.photos_restored_too', $count);
        $body = (string) $notification->getBody();

        return $notification->body($body === '' ? $line : $body . ' ' . $line);
    }
}
