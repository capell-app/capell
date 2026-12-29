<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Notifications;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Enums\AdminNotificationGroupEnum;
use Capell\Admin\Enums\NotificationChannelEnum;
use Capell\Admin\Models\AdminNotificationRoleDefault;
use Capell\Admin\Models\AdminNotificationSubscription;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationRoles;
use Capell\Admin\Support\Notifications\NotificationRules;
use Capell\Core\Support\TableName;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Everybody a notification group reaches now, by any channel or by the one named. A choice outlives the right it was
 * made under, so the right is asked again here, each time something is sent.
 */
final class ResolveAdminNotificationRecipientsAction
{
    use AsFake;
    use AsObject;

    /**
     * @return Collection<int, Model>
     */
    public function handle(AdminNotificationGroupEnum|string $group, NotificationChannelEnum|string|null $channel = null): Collection
    {
        $definition = resolve(AdminNotificationGroupRegistry::class)->get($group);

        // A group that names the person has no list: whoever sends the message says whom it is for.
        if ($definition === null || $definition->namesThePerson) {
            return new Collection;
        }

        $channel = $channel instanceof NotificationChannelEnum ? $channel->value : $channel;
        $rules = new NotificationRules;
        $people = [];

        foreach ($this->candidates($definition, $rules) as $person) {
            $key = $person::class . ':' . $person->getKey();

            if (isset($people[$key])) {
                continue;
            }

            $channels = $rules->channelsFor($person, $definition);

            if ($channel === null ? $channels !== [] : in_array($channel, $channels, true)) {
                $people[$key] = $person;
            }
        }

        return new Collection(array_values($people));
    }

    /** @return list<Model> everybody who could be reached: by default, by a choice of their own, or by a role */
    private function candidates(AdminNotificationGroupData $group, NotificationRules $rules): array
    {
        $roleKeys = $rules->roleDefaults($group)
            ->filter(static fn (AdminNotificationRoleDefault $default): bool => $default->channels !== [])
            ->pluck('role_key')
            ->all();

        return [
            ...$rules->defaultRecipients($group)->all(),
            ...$this->subscribers($group),
            ...NotificationRoles::holders(array_values($roleKeys))->all(),
        ];
    }

    /** @return list<Model> */
    private function subscribers(AdminNotificationGroupData $group): array
    {
        if (! Schema::hasTable(TableName::resolve('capell_admin_notification_subscriptions'))) {
            return [];
        }

        return array_values(AdminNotificationSubscription::query()
            ->with('user')
            ->where('group_key', $group->key)
            ->where('subscribed', true)
            ->get()
            ->map(static fn (AdminNotificationSubscription $subscription): ?Model => $subscription->user)
            ->filter(static fn (?Model $person): bool => $person instanceof Model && filled($person->getKey()))
            ->all());
    }
}
