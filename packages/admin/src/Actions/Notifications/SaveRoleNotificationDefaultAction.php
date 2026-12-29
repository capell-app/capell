<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Notifications;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Models\AdminNotificationRoleDefault;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationRoles;
use Capell\Admin\Support\Notifications\NotificationRules;
use Capell\Core\Contracts\Permissions\UserAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Stores what a role gets from a group until a person chooses. It counts on every site, so it takes somebody who
 * looks after every site.
 */
final class SaveRoleNotificationDefaultAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<string>|null  $channels  null goes back to the group's own default
     *
     * @throws AuthorizationException
     */
    public function handle(Authenticatable $actor, string $roleKey, string $groupKey, ?array $channels, bool $peopleMayChange = true): void
    {
        throw_unless(resolve(UserAccess::class)->isGlobalAdministrator($actor), AuthorizationException::class);

        $group = resolve(AdminNotificationGroupRegistry::class)->get($groupKey);
        $rules = new NotificationRules;

        throw_unless(
            $group instanceof AdminNotificationGroupData
                && array_key_exists($roleKey, NotificationRoles::all())
                && $rules->roleMayReceive($roleKey, $group),
            InvalidArgumentException::class,
            'This group cannot be set for this role.',
        );

        if ($channels === null) {
            AdminNotificationRoleDefault::query()->where('role_key', $roleKey)->where('group_key', $groupKey)->delete();

            return;
        }

        AdminNotificationRoleDefault::query()->updateOrCreate(
            ['role_key' => $roleKey, 'group_key' => $groupKey],
            ['channels' => array_values(array_intersect($group->possibleChannels(), $channels)), 'people_may_change' => $peopleMayChange],
        );
    }
}
