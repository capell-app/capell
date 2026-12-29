<?php

declare(strict_types=1);

namespace Capell\Admin\Notifications\Concerns;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Data\Notifications\NotificationChannelData;
use Capell\Admin\Enums\AdminNotificationGroupEnum;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationChannelRegistry;
use Capell\Admin\Support\Notifications\NotificationRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use LogicException;

/**
 * Lets the person, their role and the group decide by which channels a notification is sent. The class names its
 * group and has a method for each channel it can use, such as toMail(). Let it implement ShouldQueue as well: Laravel
 * then sends each channel by itself.
 *
 * @phpstan-require-extends Notification
 */
trait ChoosesNotificationChannels
{
    /** The same for every copy of one message, so that a channel everybody reads gets it once. */
    public ?string $capellMessageKey = null;

    /** Only this channel, while channels are sent one by one. */
    public ?string $capellOnlyChannel = null;

    /** The key of the group this notification belongs to. */
    abstract public function notificationGroup(): AdminNotificationGroupEnum|string;

    /** The same message, for one channel. */
    public function onlyBy(string $channel): static
    {
        $copy = clone $this;
        $copy->capellOnlyChannel = $channel;

        return $copy;
    }

    /**
     * Whether this person may read this very message. The permission of a group counts on any site, so a message about
     * one site says here who may read it there. Asked when it is sent and again when it leaves the queue.
     */
    public function mayBeReadBy(Model $person): bool
    {
        return true;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $this->capellMessageKey ??= (string) Str::uuid();

        $group = resolve(AdminNotificationGroupRegistry::class)->get($this->notificationGroup());

        // Said at once: without it the message would never reach anybody, and nobody would know.
        throw_unless($group instanceof AdminNotificationGroupData && $group->channels !== null, LogicException::class, sprintf('%s needs a registered notification group that names its channels.', static::class));

        $channels = array_filter(
            resolve(NotificationChannelRegistry::class)->all(),
            fn (NotificationChannelData $channel): bool => $channel->carries($this)
                && ($this->capellOnlyChannel === null || $this->capellOnlyChannel === $channel->via),
        );

        if (! $notifiable instanceof Model) {
            // An address somebody typed in belongs to nobody who could have chosen, so it says itself how to reach it.
            $named = $notifiable instanceof AnonymousNotifiable ? array_keys($notifiable->routes) : [];

            return array_values(array_intersect(array_column($channels, 'via'), $named));
        }

        if (! $this->mayBeReadBy($notifiable)) {
            return [];
        }

        $wanted = new NotificationRules()->channelsFor($notifiable, $group);

        return array_values(array_map(
            static fn (NotificationChannelData $channel): string => $channel->via,
            array_filter($channels, static fn (NotificationChannelData $channel): bool => in_array($channel->key, $wanted, true)),
        ));
    }

    /** Laravel asks this when the message leaves the queue, and by then a right or a choice can have changed. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (! in_array($channel, $this->via($notifiable), true)) {
            return false;
        }

        return resolve(NotificationChannelRegistry::class)->sentVia($channel)?->shared !== true || $this->isFirstOn($channel);
    }

    /** After a failure the next person's copy may go to the shared channel, or the message would reach nobody. */
    public function giveUpSharedChannel(string $channel): void
    {
        $key = $this->sharedChannelKey($channel);

        if (Cache::get($key) === $this->id) {
            Cache::forget($key);
        }
    }

    private function sharedChannelKey(string $channel): string
    {
        return 'capell:admin:notification:' . hash('sha256', $this->capellMessageKey . '|' . $channel);
    }

    /** The first of several people takes a shared channel. The same one may try again after a failure. */
    private function isFirstOn(string $channel): bool
    {
        $key = $this->sharedChannelKey($channel);

        if (Cache::add($key, $this->id, now()->addDay())) {
            return true;
        }

        $first = Cache::get($key);

        // Without a cache that keeps anything, twice is better than never.
        return $first === null || $first === $this->id;
    }
}
