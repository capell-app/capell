<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Data\Notifications\NotificationChannelData;
use Capell\Admin\Enums\NotificationChannelEnum;
use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * The ways a notification can reach somebody: Capell's own and those an extension or the site adds.
 *
 * @extends AbstractKeyedRegistry<NotificationChannelData>
 */
final class NotificationChannelRegistry extends AbstractKeyedRegistry
{
    /**
     * @param  string  $via  What Laravel calls the channel: a driver name such as "vonage", or a channel class.
     * @param  Closure(): string  $label
     * @param  string|list<string>  $messageMethod  The method a notification needs for this channel, such as "toVonage".
     * @param  bool  $shared  Everybody reads the same place, so a message for several people is sent there once.
     * @param  (Closure(): bool)|null  $isReady  Not offered while this says no.
     * @param  (Closure(Model): bool)|null  $reaches  Whether it can reach this person, such as only people with a number.
     */
    public function register(
        NotificationChannelEnum|string $key,
        string $via,
        Closure $label,
        string|array $messageMethod,
        bool $shared = false,
        ?Closure $isReady = null,
        ?Closure $reaches = null,
    ): self {
        $key = $key instanceof NotificationChannelEnum ? $key->value : $key;

        throw_if(preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $key) !== 1, InvalidArgumentException::class, 'A notification channel key is a short lowercase name.');

        $this->setItem($key, new NotificationChannelData(
            key: $key,
            via: $via,
            label: $label,
            messageMethods: (array) $messageMethod,
            shared: $shared,
            isReady: $isReady,
            reaches: $reaches,
        ));

        return $this;
    }

    public function get(NotificationChannelEnum|string $key): ?NotificationChannelData
    {
        return $this->getItem($key instanceof NotificationChannelEnum ? $key->value : $key);
    }

    /** The channel Laravel knows by this name. */
    public function sentVia(string $via): ?NotificationChannelData
    {
        return array_find($this->allItems(), static fn (NotificationChannelData $channel): bool => $channel->via === $via);
    }

    /** @return array<string, NotificationChannelData> */
    public function all(): array
    {
        return $this->allItems();
    }

    /** @return array<string, NotificationChannelData> those that can be offered now */
    public function ready(): array
    {
        return array_filter($this->allItems(), static fn (NotificationChannelData $channel): bool => $channel->isReady());
    }
}
