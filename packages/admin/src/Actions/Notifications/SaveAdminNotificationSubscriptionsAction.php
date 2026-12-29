<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Notifications;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationRules;
use Capell\Admin\Support\Notifications\StoredNotificationChoice;
use Capell\Core\Support\TableName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Stores a plain yes or no for each group. A group that must be sent, or that only the person can switch on, is left
 * alone. Somebody who already gets a group keeps the channels they chose for it.
 */
final class SaveAdminNotificationSubscriptionsAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<int, string>  $subscribedGroupKeys
     * @param  list<string>|null  $onlyGroupKeys  the groups to store something for; null for every one
     */
    public function handle(Model $user, array $subscribedGroupKeys, ?array $onlyGroupKeys = null): void
    {
        if (! Schema::hasTable(TableName::resolve('capell_admin_notification_subscriptions'))) {
            return;
        }

        $rules = new NotificationRules;

        $groups = array_filter(
            resolve(AdminNotificationGroupRegistry::class)->all(),
            static fn (AdminNotificationGroupData $group): bool => ! $group->mustBeSent
                && ! $group->onlyByChoice
                && ($onlyGroupKeys === null || in_array($group->key, $onlyGroupKeys, true)),
        );

        foreach ($groups as $group) {
            $subscribed = in_array($group->key, $subscribedGroupKeys, true);
            $before = $rules->storedChoice($user, $group);

            StoredNotificationChoice::put($user, $group->key, $subscribed, $subscribed && $before?->subscribed ? $before->channels : null);
        }
    }
}
