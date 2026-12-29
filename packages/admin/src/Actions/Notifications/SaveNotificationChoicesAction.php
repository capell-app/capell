<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Notifications;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Data\Notifications\NotificationChoiceData;
use Capell\Admin\Support\Notifications\AdminNotificationGroupRegistry;
use Capell\Admin\Support\Notifications\NotificationRules;
use Capell\Admin\Support\Notifications\StoredNotificationChoice;
use Capell\Core\Support\TableName;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Stores by which channels somebody wants each group. Only what differs from what they get now becomes a choice, so
 * whatever they left alone goes on following their role.
 */
final class SaveNotificationChoicesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, list<string>>  $channelsByGroup  the ticked channels of each group shown
     *
     * @throws AuthorizationException when the actor may not edit this person
     */
    public function handle(Authenticatable $actor, Model $person, array $channelsByGroup): void
    {
        $isOwn = $actor instanceof Model && $actor::class === $person::class && (string) $actor->getKey() === (string) $person->getKey();

        throw_unless($isOwn || Gate::forUser($actor)->allows('update', $person), AuthorizationException::class);

        if (! Schema::hasTable(TableName::resolve('capell_admin_notification_subscriptions'))) {
            return;
        }

        $registry = resolve(AdminNotificationGroupRegistry::class);
        $rules = new NotificationRules;

        foreach ($channelsByGroup as $groupKey => $ticked) {
            $group = $registry->get((string) $groupKey);
            $choice = $group instanceof AdminNotificationGroupData ? $rules->choiceFor($person, $group) : null;
            // Asked again here: the screen can be older than the person's rights, and a request can name any group.
            if (! $choice instanceof NotificationChoiceData) {
                continue;
            }

            if (! $choice->mayChange) {
                continue;
            }

            if ($group->onlyByChoice && ! $isOwn) {
                continue;
            }

            $ticked = array_values(array_intersect($choice->offered, $ticked));

            if (array_diff($ticked, $choice->chosen) === [] && array_diff($choice->chosen, $ticked) === []) {
                continue;
            }

            // A channel that is not connected at the moment is not on the screen, so a choice for it stays.
            $before = $rules->storedChoice($person, $group);
            $kept = $before?->subscribed === true ? array_diff($group->understood($before->channels ?? []), $choice->offered) : [];
            $channels = [...$ticked, ...array_values($kept)];

            StoredNotificationChoice::put($person, $group->key, $channels !== [], $channels);
        }
    }
}
