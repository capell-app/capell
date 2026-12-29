<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Enums\AdminNotificationGroupEnum;
use Capell\Admin\Enums\NotificationChannelEnum;
use Capell\Admin\Enums\NotificationFrequencyEnum;
use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** @extends AbstractKeyedRegistry<AdminNotificationGroupData> */
final class AdminNotificationGroupRegistry extends AbstractKeyedRegistry
{
    /**
     * @param  Closure(): Collection<int, Model>  $defaultRecipients
     * @param  (Closure(Model): bool)|null  $canReceive  Re-checked for every subscriber when a notification is sent; null accepts any subscriber.
     * @param  list<NotificationChannelEnum|string>|null  $channels  The channels its messages can use. Name them once its classes use ChoosesNotificationChannels; without them the group is only on or off.
     * @param  list<NotificationChannelEnum|string>  $defaultChannels  What somebody gets who has chosen nothing. Name what the group sent before, so that nobody gets more after an update.
     * @param  bool  $mustBeSent  Nobody can switch it off: account security, sign-in and invitations.
     * @param  bool  $onlyByChoice  Off until the person switches it on, such as a newsletter; no role and no administrator can.
     * @param  bool  $namesThePerson  Each message is for the one person it is about, so there is no list of recipients.
     * @param  string|null  $permission  The permission somebody needs to receive it, asked again when it is sent.
     */
    public function register(
        AdminNotificationGroupEnum|string $key,
        string $label,
        string $description,
        Closure $defaultRecipients,
        ?Closure $canReceive = null,
        ?array $channels = null,
        array $defaultChannels = [],
        ?NotificationFrequencyEnum $frequency = null,
        bool $mustBeSent = false,
        bool $onlyByChoice = false,
        bool $namesThePerson = false,
        ?string $permission = null,
    ): self {
        $resolvedKey = $key instanceof AdminNotificationGroupEnum ? $key->value : $key;

        throw_if(trim($resolvedKey) === '', InvalidArgumentException::class, 'Notification group key must not be empty.');

        $channels = $channels === null ? null : $this->channelKeys($channels);
        $defaultChannels = $this->channelKeys($defaultChannels);

        throw_if(array_diff($defaultChannels, $channels ?? []) !== [], InvalidArgumentException::class, sprintf('Notification group [%s] has a default channel it does not list.', $resolvedKey));
        throw_if($mustBeSent && ($onlyByChoice || $defaultChannels === []), InvalidArgumentException::class, sprintf('Notification group [%s] must be sent, so it needs a default channel and cannot wait for a choice.', $resolvedKey));
        throw_if($onlyByChoice && $defaultChannels !== [], InvalidArgumentException::class, sprintf('Notification group [%s] is off until somebody chooses it, so it has no default channel.', $resolvedKey));

        $this->setItem($resolvedKey, new AdminNotificationGroupData(
            key: $resolvedKey,
            label: $label,
            description: $description,
            defaultRecipients: $defaultRecipients,
            canReceive: $canReceive,
            channels: $channels,
            defaultChannels: $defaultChannels,
            frequency: $frequency,
            mustBeSent: $mustBeSent,
            onlyByChoice: $onlyByChoice,
            namesThePerson: $namesThePerson,
            permission: $permission,
        ));

        return $this;
    }

    public function get(AdminNotificationGroupEnum|string $key): ?AdminNotificationGroupData
    {
        $resolvedKey = $key instanceof AdminNotificationGroupEnum ? $key->value : $key;

        return $this->getItem($resolvedKey);
    }

    /**
     * @return array<string, AdminNotificationGroupData>
     */
    public function all(): array
    {
        $groups = $this->allItems();

        uasort(
            $groups,
            static fn (AdminNotificationGroupData $first, AdminNotificationGroupData $second): int => strnatcasecmp($first->label, $second->label),
        );

        return $groups;
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        return collect($this->all())
            ->mapWithKeys(static fn (AdminNotificationGroupData $group): array => [$group->key => $group->label])
            ->all();
    }

    /**
     * @param  list<NotificationChannelEnum|string>  $channels
     * @return list<string>
     */
    private function channelKeys(array $channels): array
    {
        return array_values(array_unique(array_map(
            static fn (NotificationChannelEnum|string $channel): string => $channel instanceof NotificationChannelEnum ? $channel->value : $channel,
            $channels,
        )));
    }
}
