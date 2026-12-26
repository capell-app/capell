<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use Capell\Core\Support\Activity\ActivityLogCompat;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\Models\Role as StoredRole;

/**
 * What the change log of the Roles screen says about one role, asked before an upgrade gives it a default permission.
 *
 * A permission whose last change took it away stays away. Where the log no longer goes back to the time of the role,
 * nothing says why the role lacks a permission the site had already, so that stays as it is too.
 */
final readonly class RoleChangeHistory
{
    /** @param  array<string, true>  $takenAway */
    private function __construct(private array $takenAway, private ?CarbonInterface $silentBefore) {}

    public static function of(Role $role): self
    {
        if (! $role instanceof Model) {
            return new self([], null);
        }

        $activity = new (ActivityLogCompat::activityModelClass());

        if (! $activity->getConnection()->getSchemaBuilder()->hasTable($activity->getTable())) {
            return new self([], null);
        }

        $takenAway = [];
        $changes = $activity->newQuery()
            ->whereIn('subject_type', array_values(array_unique([$role::class, $role->getMorphClass(), StoredRole::class])))
            ->where('subject_id', $role->getKey())
            ->orderBy($activity->getKeyName())
            ->cursor();

        foreach ($changes as $change) {
            $before = self::permissions($change, 'old');
            $after = self::permissions($change, 'attributes');
            $takenAway = array_diff_key($takenAway, array_flip($after)) + array_fill_keys(array_diff($before, $after), true);
        }

        return new self($takenAway, self::silentBefore($activity, $role));
    }

    /** @param  mixed  $permissionMadeAt  when the site got the permission; without a date it counts as an old one */
    public function keepsAway(string $permission, mixed $permissionMadeAt): bool
    {
        if (isset($this->takenAway[$permission])) {
            return true;
        }

        return $this->silentBefore instanceof CarbonInterface
            && (! $permissionMadeAt instanceof DateTimeInterface || $this->silentBefore->greaterThan($permissionMadeAt));
    }

    /**
     * The time the log says nothing about, when that is part of the role's life. A site's log starts on the day it is
     * installed, so one that starts later has been cleared, unless its very first entry is still there.
     */
    private static function silentBefore(Model $activity, Model $role): ?CarbonInterface
    {
        $first = $activity->newQuery()->orderBy($activity->getKeyName())->first();
        $startsAt = $first?->getAttribute('created_at');
        $madeAt = $role->getAttribute('created_at');

        if ($first instanceof Model && (int) $first->getKey() === 1) {
            return null;
        }

        $silentBefore = ($startsAt instanceof DateTimeInterface ? CarbonImmutable::instance($startsAt) : CarbonImmutable::now())->subDay();

        return $madeAt instanceof DateTimeInterface && $silentBefore->lessThanOrEqualTo($madeAt) ? null : $silentBefore;
    }

    /** @return list<string> */
    private static function permissions(Model $change, string $key): array
    {
        $names = ActivityLogCompat::attributeValues($change, $key)['permissions'] ?? [];

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }
}
