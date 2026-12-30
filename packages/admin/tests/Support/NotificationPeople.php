<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationRules;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final class NotificationPeople
{
    /**
     * @param  iterable<Model>  $people
     * @return Collection<int, Model>
     */
    public static function these(iterable $people): Collection
    {
        $list = new Collection;

        foreach ($people as $person) {
            $list->push($person);
        }

        return $list;
    }

    /** @return list<string> the channels a group reaches this person by */
    public static function channels(Model $person, string $group): array
    {
        return new NotificationRules()->channelsFor($person, self::group($group));
    }

    public static function group(string $key): AdminNotificationGroupData
    {
        return resolve(AdminNotificationGroupRegistry::class)->get($key) ?? throw new InvalidArgumentException($key);
    }
}
