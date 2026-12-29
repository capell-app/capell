<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Notifications;

use Capell\Admin\Enums\NotificationFrequencyEnum;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

final class AdminNotificationGroupData extends Data
{
    /** Stands for "the way the extension sends it" in a group that names no channels. */
    public const string AS_THE_EXTENSION_SENDS = '*';

    /**
     * @param  Closure(): Collection<int, Model>  $defaultRecipients
     * @param  (Closure(Model): bool)|null  $canReceive  Whether a subscribed user may still receive this group; null accepts any subscriber.
     * @param  list<string>|null  $channels  The channels its messages can use; null for a group that is only on or off.
     * @param  list<string>  $defaultChannels  What somebody gets who has chosen nothing.
     * @param  bool  $mustBeSent  Nobody can switch it off.
     * @param  bool  $onlyByChoice  Off until the person switches it on; no role and no administrator can.
     * @param  bool  $namesThePerson  Each message is for the one person it is about, so there is no list of recipients.
     * @param  string|null  $permission  The permission somebody needs to receive it, such as "ViewAny:Order".
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public Closure $defaultRecipients,
        public ?Closure $canReceive = null,
        public ?array $channels = null,
        public array $defaultChannels = [],
        public ?NotificationFrequencyEnum $frequency = null,
        public bool $mustBeSent = false,
        public bool $onlyByChoice = false,
        public bool $namesThePerson = false,
        public ?string $permission = null,
    ) {}

    /**
     * Stored channels as this group understands them now: the group may have named its channels after somebody chose,
     * or no longer have one of them.
     *
     * @param  array<mixed>  $channels
     * @return list<string>
     */
    public function understood(array $channels): array
    {
        if ($this->channels === null) {
            return $channels === [] ? [] : [self::AS_THE_EXTENSION_SENDS];
        }

        return in_array(self::AS_THE_EXTENSION_SENDS, $channels, true)
            ? $this->defaultChannels
            : array_values(array_intersect($this->channels, $channels));
    }

    /** @return list<string> */
    public function standardChannels(): array
    {
        return $this->channels === null ? [self::AS_THE_EXTENSION_SENDS] : $this->defaultChannels;
    }

    /** @return list<string> every channel somebody could be offered */
    public function possibleChannels(): array
    {
        return $this->channels ?? [self::AS_THE_EXTENSION_SENDS];
    }
}
