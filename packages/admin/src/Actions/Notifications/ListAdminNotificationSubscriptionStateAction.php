<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Notifications;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationRules;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** The groups somebody gets now, by any channel. What must be sent is no choice, so it is not among them. */
final class ListAdminNotificationSubscriptionStateAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array<int, string>
     */
    public function handle(Model $user): array
    {
        $rules = new NotificationRules;

        return array_values(array_map(
            static fn (AdminNotificationGroupData $group): string => $group->key,
            array_filter(
                resolve(AdminNotificationGroupRegistry::class)->all(),
                static fn (AdminNotificationGroupData $group): bool => ! $group->mustBeSent && $rules->channelsFor($user, $group) !== [],
            ),
        ));
    }
}
