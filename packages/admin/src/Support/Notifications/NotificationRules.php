<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Data\Notifications\AdminNotificationGroupData;
use Capell\Admin\Data\Notifications\NotificationChannelData;
use Capell\Admin\Data\Notifications\NotificationChoiceData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Models\AdminNotificationRoleDefault;
use Capell\Admin\Models\AdminNotificationSubscription;
use Capell\Core\Support\Permissions\HostUserType;
use Capell\Core\Support\TableName;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Decides what somebody gets from a notification group, and by which channels. The first that has an answer decides:
 *
 * 1. what must be sent: the group says so, or an administrator let nobody with the role change it;
 * 2. the person's own choice;
 * 3. the default of their role, and with several roles everything any of them sends;
 * 4. the group's own default.
 *
 * Nobody gets anything they may not receive, and only by a channel that is ready and reaches them.
 *
 * One object answers for one job or one screen: it reads the defaults once. Make a new one for the next.
 */
final class NotificationRules
{
    /** @var array<string, Collection<int, AdminNotificationRoleDefault>> */
    private array $roleDefaults = [];

    /** @var array<string, Collection<int, Model>> */
    private array $defaultRecipients = [];

    /** @var array<string, list<string>> */
    private array $roles = [];

    /** @var list<string>|null */
    private ?array $listedRoles = null;

    /** @var array<string, bool> */
    private array $tables = [];

    /** @var array<string, NotificationChannelData>|null */
    private ?array $channels = null;

    /** @return list<string> the keys of the channels this group reaches the person by; empty when they get nothing */
    public function channelsFor(Model $person, AdminNotificationGroupData $group): array
    {
        if (! $this->mayReceive($person, $group)) {
            return [];
        }

        return $this->usable($person, $group, $this->decided($person, $group));
    }

    /** A row of the Notifications screen, or null when the person may not receive the group. */
    public function choiceFor(Model $person, AdminNotificationGroupData $group): ?NotificationChoiceData
    {
        if (! $this->mayReceive($person, $group)) {
            return null;
        }

        return new NotificationChoiceData(
            group: $group,
            offered: $this->usable($person, $group, $group->possibleChannels()),
            chosen: $this->usable($person, $group, $this->decided($person, $group)),
            mayChange: ! $group->mustBeSent && ! $this->isFixedByRole($person, $group),
        );
    }

    /** Asked for the Notifications screen, when a choice is saved, and again when a message is sent. */
    public function mayReceive(Model $person, AdminNotificationGroupData $group): bool
    {
        // The queue brings back an account that was closed but kept.
        if (method_exists($person, 'trashed') && $person->trashed()) {
            return false;
        }

        if ($group->permission !== null && ! NotificationRoles::mayAnywhere($person, $group->permission)) {
            return false;
        }

        if ($group->canReceive instanceof Closure) {
            return ($group->canReceive)($person) || $this->isDefaultRecipient($person, $group);
        }

        if ($group->permission !== null || $group->mustBeSent || $group->onlyByChoice || $group->namesThePerson) {
            return true;
        }

        // The extension does not say who may have it. So it takes somebody who decided: the extension by its own
        // list, or an administrator by a yes on the person's account or for their role.
        $choice = $this->storedChoice($person, $group);
        if ($this->isDefaultRecipient($person, $group)) {
            return true;
        }

        if ($choice instanceof AdminNotificationSubscription && ($choice->subscribed || $choice->channels !== null)) {
            return true;
        }

        if ($this->storedRoleDefaults($person, $group)->contains(static fn (AdminNotificationRoleDefault $default): bool => $default->channels !== [])) {
            return true;
        }

        // Somebody who may edit accounts decides this for others, so also for themselves. Not asked of the policy:
        // it lets everybody change their own account.
        return NotificationRoles::mayAnywhere($person, ResourceEnum::User->permission('update'));
    }

    /** Whether the group can be set for this role. */
    public function roleMayReceive(string $roleKey, AdminNotificationGroupData $group): bool
    {
        if ($group->mustBeSent || $group->onlyByChoice) {
            return false;
        }

        return ($group->permission === null && ! $group->canReceive instanceof Closure) || $this->roleIsKnownToReceive($roleKey, $group);
    }

    /**
     * What a role gets now, for the settings screen: what an administrator chose, or whether the group goes to somebody
     * with this role by itself.
     *
     * @return list<string>
     */
    public function channelsOfRole(string $roleKey, AdminNotificationGroupData $group): array
    {
        $stored = $this->roleDefault($roleKey, $group);

        if ($stored instanceof AdminNotificationRoleDefault) {
            return $group->understood($stored->channels);
        }

        return $group->namesThePerson || $this->defaultRecipients($group)->contains(fn (Model $person): bool => in_array($roleKey, $this->rolesOf($person), true))
            ? $group->standardChannels()
            : [];
    }

    public function roleDefault(string $roleKey, AdminNotificationGroupData $group): ?AdminNotificationRoleDefault
    {
        return $this->roleDefaults($group)->firstWhere('role_key', $roleKey);
    }

    public function storedChoice(Model $person, AdminNotificationGroupData $group): ?AdminNotificationSubscription
    {
        if (! $this->hasTable('capell_admin_notification_subscriptions')) {
            return null;
        }

        return AdminNotificationSubscription::query()
            ->whereIn('user_type', HostUserType::namesFor($person))
            ->where('user_id', $person->getKey())
            ->where('group_key', $group->key)
            ->latest('id')
            ->first();
    }

    /** @return Collection<int, AdminNotificationRoleDefault> what administrators chose for roles, for this group */
    public function roleDefaults(AdminNotificationGroupData $group): Collection
    {
        // A role never switches on what a person has to ask for themselves.
        if ($group->onlyByChoice || ! $this->hasTable('capell_admin_notification_role_defaults')) {
            return new Collection;
        }

        return $this->roleDefaults[$group->key] ??= AdminNotificationRoleDefault::query()->where('group_key', $group->key)->get();
    }

    /** @return Collection<int, Model> whom the group reaches when nobody has chosen anything */
    public function defaultRecipients(AdminNotificationGroupData $group): Collection
    {
        return $this->defaultRecipients[$group->key] ??= ($group->defaultRecipients)()
            ->filter(static fn (Model $person): bool => filled($person->getKey()))
            ->values();
    }

    /**
     * @param  list<string>  $channels
     * @return list<string>
     */
    public function usable(Model $person, AdminNotificationGroupData $group, array $channels): array
    {
        $channels = $group->understood($channels);

        if ($group->channels === null) {
            return $channels;
        }

        $this->channels ??= resolve(NotificationChannelRegistry::class)->ready();

        return array_values(array_filter(
            $channels,
            fn (string $channel): bool => isset($this->channels[$channel]) && $this->channels[$channel]->reaches($person),
        ));
    }

    /** @return list<string> */
    private function decided(Model $person, AdminNotificationGroupData $group): array
    {
        if ($group->mustBeSent) {
            return $group->standardChannels();
        }

        $byRole = $this->channelsByRole($person, $group);

        if ($byRole !== null && $this->isFixedByRole($person, $group)) {
            return $byRole;
        }

        $choice = $this->storedChoice($person, $group);

        if ($choice instanceof AdminNotificationSubscription) {
            // A yes from before there were channels means what the group sends by default, and never more.
            return $choice->subscribed ? ($choice->channels ?? $group->standardChannels()) : [];
        }

        return $byRole ?? $this->byGroup($person, $group);
    }

    /** @return list<string> */
    private function byGroup(Model $person, AdminNotificationGroupData $group): array
    {
        return ! $group->onlyByChoice && ($group->namesThePerson || $this->isDefaultRecipient($person, $group))
            ? $group->standardChannels()
            : [];
    }

    /**
     * What the person's roles send, together; null when nobody has set anything for one of them.
     *
     * @return list<string>|null
     */
    private function channelsByRole(Model $person, AdminNotificationGroupData $group): ?array
    {
        $stored = $this->storedRoleDefaults($person, $group);

        if ($stored->isEmpty()) {
            return null;
        }

        $channels = $stored->flatMap(static fn (AdminNotificationRoleDefault $default): array => $group->understood($default->channels))->all();

        // A role nobody has set still sends the group's default, if it is a role that gets this group.
        // Where the group does not say which roles those are, it is every role the settings screen lists.
        foreach (array_diff($this->rolesOf($person), $stored->pluck('role_key')->all()) as $roleKey) {
            if ($this->roleIsKnownToReceive($roleKey, $group) || ($this->roleMayReceive($roleKey, $group) && $this->isListed($roleKey))) {
                $channels = [...$channels, ...$this->byGroup($person, $group)];
            }
        }

        return array_values(array_unique($channels));
    }

    private function isFixedByRole(Model $person, AdminNotificationGroupData $group): bool
    {
        return $this->storedRoleDefaults($person, $group)->contains(static fn (AdminNotificationRoleDefault $default): bool => ! $default->people_may_change);
    }

    /** Known from what the group asks for. A check in code can only be asked about a person, so there only super admins are. */
    private function roleIsKnownToReceive(string $roleKey, AdminNotificationGroupData $group): bool
    {
        if (NotificationRoles::isSuperAdmin($roleKey)) {
            return true;
        }

        return $group->permission !== null && NotificationRoles::gives($roleKey, $group->permission);
    }

    /** @return Collection<int, AdminNotificationRoleDefault> */
    private function storedRoleDefaults(Model $person, AdminNotificationGroupData $group): Collection
    {
        $defaults = $this->roleDefaults($group);

        // What was set for a role that may no longer receive the group is on no screen, so nobody could take it back.
        return $defaults->isEmpty() ? $defaults : $defaults->whereIn('role_key', $this->rolesOf($person))
            ->filter(fn (AdminNotificationRoleDefault $default): bool => $this->roleMayReceive($default->role_key, $group))
            ->values();
    }

    /** Whether the role is one an administrator can see: a hidden one, such as for signing in, sends nothing. */
    private function isListed(string $roleKey): bool
    {
        $this->listedRoles ??= array_map(strval(...), array_keys(NotificationRoles::all()));

        return in_array($roleKey, $this->listedRoles, true);
    }

    private function isDefaultRecipient(Model $person, AdminNotificationGroupData $group): bool
    {
        return $this->defaultRecipients($group)->contains(static fn (Model $recipient): bool => $recipient->is($person)
            || ($recipient::class === $person::class && (string) $recipient->getKey() === (string) $person->getKey()));
    }

    /** @return list<string> */
    private function rolesOf(Model $person): array
    {
        return $this->roles[$person::class . ':' . $person->getKey()] ??= NotificationRoles::heldBy($person);
    }

    /** Between a new release and its migrations a table can still be missing, and messages go on as before. */
    private function hasTable(string $name): bool
    {
        return $this->tables[$name] ??= Schema::hasTable(TableName::resolve($name));
    }
}
