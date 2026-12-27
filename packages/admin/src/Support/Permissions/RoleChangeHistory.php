<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Permissions;

use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Core\Support\Activity\ActivityLogCompat;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\Models\Role as StoredRole;

/**
 * What the change log of the Roles screen says about one role, asked before an upgrade gives it a default permission.
 *
 * A permission whose last change took it away stays away, unless that screen dropped it by itself. Where the log no
 * longer goes back to the time of the role, or is switched off, nothing says why the role lacks a permission the site
 * had already, so that stays as it is too.
 */
final readonly class RoleChangeHistory
{
    /** The actions with a tick box on every resource. */
    private const array ACTIONS = ['viewAny', 'view', 'create', 'update', 'delete', 'deleteAny', 'restore', 'forceDelete', 'forceDeleteAny', 'restoreAny', 'replicate', 'reorder'];

    /**
     * @param  array<string, true>  $takenAway
     * @param  array<string, true>  $dropped
     */
    private function __construct(private array $takenAway, private array $dropped, private ?CarbonInterface $silentBefore) {}

    public static function of(Role $role): self
    {
        if (! $role instanceof Model) {
            return new self([], [], null);
        }

        $activity = new (ActivityLogCompat::activityModelClass());

        if (! $activity->getConnection()->getSchemaBuilder()->hasTable($activity->getTable())) {
            return new self([], [], null);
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

        $chosen = array_filter($takenAway, self::hadTickBox(...), ARRAY_FILTER_USE_KEY);

        return new self($chosen, array_diff_key($takenAway, $chosen), self::silentBefore($activity, $role));
    }

    /** Whether the last change to a permission was that the screen dropped it, without a tick box for it. */
    public function droppedByItself(string $permission): bool
    {
        return isset($this->dropped[$permission]);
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
     * installed, so one that starts later has been cleared, whatever number its first entry has: an emptied table
     * counts from one again. A log that is switched off says nothing about what changed since.
     */
    private static function silentBefore(Model $activity, Model $role): ?CarbonInterface
    {
        $first = $activity->newQuery()->orderBy($activity->getKeyName())->first();
        $startsAt = (bool) config('activitylog.enabled', true) ? $first?->getAttribute('created_at') : null;
        $madeAt = $role->getAttribute('created_at');
        $silentBefore = ($startsAt instanceof DateTimeInterface ? CarbonImmutable::instance($startsAt) : CarbonImmutable::now())->subDay();

        return $madeAt instanceof DateTimeInterface && $silentBefore->lessThanOrEqualTo($madeAt) ? null : $silentBefore;
    }

    /**
     * Whether the Roles screen of 1.0.91 and earlier, the releases that could change a default role, can have shown a tick
     * box for a permission. It listed the actions on each resource, the pages and the widgets. A site could add names on
     * Shield's tab for custom permissions, as Capell's own settings for Shield do where a site published them. Saving a
     * role there dropped everything else, and the log calls that removed although nobody chose it.
     *
     * Only the form of the name counts, not whether such a resource exists: in doubt somebody took the permission away.
     * Shield writes a custom name in the case of the site, so in Pascal case its box for `page.rollback` was for another
     * permission, `PageRollback`, and nobody could take the first one away there.
     */
    private static function hadTickBox(string $permission): bool
    {
        $shield = Utils::getConfig();
        $actions = [
            ...self::ACTIONS,
            ...Arr::flatten([(array) data_get($shield, 'policies.methods'), (array) data_get($shield, 'resources.manage')]),
            data_get($shield, 'pages.prefix'),
            data_get($shield, 'widgets.prefix'),
        ];

        foreach (array_filter($actions, is_string(...)) as $action) {
            if (str_starts_with($permission, FilamentShield::defaultPermissionKeyBuilder($action, (string) data_get($shield, 'permissions.separator'), '', (string) data_get($shield, 'permissions.case')))) {
                return true;
            }
        }

        if (! Utils::isCustomPermissionTabEnabled()) {
            return false;
        }

        if (array_key_exists($permission, FilamentShield::transformCustomPermissions())) {
            return true;
        }

        $named = collect((array) config('filament-shield.custom_permissions'))->map(static fn (mixed $label, int|string $key): mixed => is_int($key) ? $label : $key);

        // Earlier versions of Shield wrote some names another way, so where it can have used this one, somebody chose it.
        // An older version passes over the setting that keeps names as written, so the setting itself counts here.
        return $named->contains($permission)
            && (data_get($shield, 'permissions.format_custom_permission_keys') === false
                || data_get($shield, 'permissions.case') !== 'pascal'
                || Str::studly($permission) === $permission);
    }

    /** @return list<string> */
    private static function permissions(Model $change, string $key): array
    {
        $names = ActivityLogCompat::attributeValues($change, $key)['permissions'] ?? [];

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }
}
