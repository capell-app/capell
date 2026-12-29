<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Models\AdminNotificationSubscription;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\TableName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/** Writes what one person gets from one group. */
final class StoredNotificationChoice
{
    /** @param  list<string>|null  $channels  null for a plain yes or no */
    public static function put(Model $person, string $groupKey, bool $subscribed, ?array $channels): void
    {
        $table = TableName::resolve('capell_admin_notification_subscriptions');

        // Before the update's migrations have run there is no place for channels yet.
        $values = ['subscribed' => $subscribed] + (Schema::hasColumn($table, 'channels') ? ['channels' => $channels] : []);

        $rows = AdminNotificationSubscription::query()
            ->whereIn('user_type', HostUserType::namesFor($person))
            ->where('user_id', $person->getKey())
            ->where('group_key', $groupKey)
            ->get();

        if ($rows->isEmpty()) {
            AdminNotificationSubscription::query()->updateOrCreate(
                ['user_type' => $person::class, 'user_id' => $person->getKey(), 'group_key' => $groupKey],
                $values,
            );

            return;
        }

        // An application can have the same person under an earlier name too, and both rows have to agree.
        $rows->each(static fn (AdminNotificationSubscription $row): bool => $row->fill($values)->save());
    }
}
