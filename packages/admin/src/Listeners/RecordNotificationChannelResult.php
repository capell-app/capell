<?php

declare(strict_types=1);

namespace Capell\Admin\Listeners;

use Capell\Admin\Models\AdminNotificationChannel;
use Capell\Admin\Notifications\ChannelTestNotification;
use Capell\Admin\Notifications\Concerns\ChoosesNotificationChannels;
use Capell\Admin\Support\Notifications\NotificationChannelRegistry;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Throwable;

/**
 * Remembers for Site health that a channel could not send, until a message gets through again. Only when it happened
 * is kept: what went wrong is in the application's log, and can name people or addresses.
 */
final class RecordNotificationChannelResult
{
    public function handle(NotificationSent|NotificationFailed $event): void
    {
        $uses = class_uses_recursive($event->notification);

        if (! $event->notification instanceof ChannelTestNotification && ! in_array(ChoosesNotificationChannels::class, $uses, true)) {
            return;
        }

        try {
            $channel = resolve(NotificationChannelRegistry::class)->sentVia((string) $event->channel);

            if ($channel === null) {
                return;
            }

            if ($event instanceof NotificationFailed) {
                if ($channel->shared && method_exists($event->notification, 'giveUpSharedChannel')) {
                    $event->notification->giveUpSharedChannel($channel->via);
                }

                AdminNotificationChannel::query()->updateOrCreate(['channel' => $channel->key], ['last_failed_at' => now()]);

                return;
            }

            AdminNotificationChannel::query()->where('channel', $channel->key)->whereNotNull('last_failed_at')->update(['last_failed_at' => null]);
        } catch (Throwable $throwable) {
            // A note for Site health must never stop a message.
            report($throwable);
        }
    }
}
