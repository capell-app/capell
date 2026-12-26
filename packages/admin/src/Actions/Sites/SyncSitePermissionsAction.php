<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Sites;

use Capell\Admin\Actions\Users\GrantPanelAccessAction;
use Capell\Admin\Data\SitePermissions\SiteAccessGivenData;
use Capell\Admin\Data\SitePermissions\SitePermissionChangeData;
use Capell\Admin\Data\SitePermissions\SitePermissionsReviewData;
use Capell\Admin\Data\SitePermissions\SyncSitePermissionsData;
use Capell\Admin\Data\SitePermissions\UserSiteRoleAssignmentData;
use Capell\Admin\Support\Users\AccountWideRoles;
use Capell\Admin\Support\Users\RoleGrantGuard;
use Capell\Admin\Support\Users\RoleLabel;
use Capell\Admin\Support\Users\RolesThatOpenAdmin;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * @method static void run(User $actor, Site $site, SyncSitePermissionsData $input, ?string $confirmationToken = null)
 */
final class SyncSitePermissionsAction
{
    use AsFake;
    use AsObject;

    public function handle(User $actor, Site $site, SyncSitePermissionsData $input, ?string $confirmationToken = null): void
    {
        $this->synchronise($actor, $site, static fn (): SyncSitePermissionsData => $input, $confirmationToken);
    }

    /**
     * Gives one person extra roles on a site and leaves everyone else's access as it is.
     * Adding roles never removes any, so no review step is needed; the same checks as
     * the Manage site permissions form still apply to the actor, the person and the roles.
     *
     * A role that works in the admin lets the person sign in, also when they held it here already:
     * whoever gives it asks for them to work here.
     *
     * @param  list<int>  $roleIds
     * @param  bool  $newAccount  The actor has just created this account themselves, so it is on no site where they could see it.
     */
    public function grant(User $actor, Site $site, User $user, array $roleIds, bool $newAccount = false): SiteAccessGivenData
    {
        $this->refuseRolesBeyondTheActor($actor, $site, $roleIds);

        $userId = (int) $user->getKey();

        // Current roles are read after the site lock is taken: reading them first would let a
        // concurrent role removal be written straight back. Only this person's are read, so giving
        // someone many sites does not load everyone who works on each of them.
        return $this->synchronise($actor, $site, function () use ($site, $userId, $roleIds): SyncSitePermissionsData {
            $heldRoleIds = array_column($this->currentRows($site, lock: true, onlyUserId: $userId), 'role_id');

            return SyncSitePermissionsData::fromArray([
                'assignments' => [['user_id' => $userId, 'role_ids' => [...$heldRoleIds, ...$roleIds]]],
            ]);
        }, onlyUserId: $userId, newUserId: $newAccount && $user->wasRecentlyCreated ? $userId : null, givenRoleIds: $roleIds);
    }

    /**
     * Gives one person exactly these roles on a site they already work on, or takes them off it
     * when there are none, and leaves everyone else's access as it is. The person asking has
     * confirmed what is taken away; the same checks still apply to the actor, the person and the roles.
     * A role that works in the admin lets the person sign in, also when they held it here already: see grant().
     *
     * @param  list<int>  $roleIds
     */
    public function replace(User $actor, Site $site, User $user, array $roleIds): void
    {
        $this->refuseRolesBeyondTheActor($actor, $site, $roleIds);

        $userId = (int) $user->getKey();

        $this->synchronise($actor, $site, function () use ($site, $userId, $roleIds): SyncSitePermissionsData {
            // Someone else may have taken this person off the site since the page was opened: never put them back.
            if ($this->currentRows($site, lock: true, onlyUserId: $userId) === []) {
                $this->stale();
            }

            return SyncSitePermissionsData::fromArray([
                'assignments' => $roleIds === [] ? [] : [['user_id' => $userId, 'role_ids' => $roleIds]],
            ]);
        }, onlyUserId: $userId, revocationsConfirmed: true, givenRoleIds: $roleIds);
    }

    /**
     * @param  int|null  $onlyUserId  Compare this one person's roles and leave everyone else's out of the review.
     * @param  bool  $givesRole  That person is being given a role, so the actor must be allowed to change them even when they hold it already.
     */
    public function review(User $actor, Site $site, SyncSitePermissionsData $input, ?string $baseline = null, bool $lock = false, ?int $onlyUserId = null, ?int $newUserId = null, bool $givesRole = false): SitePermissionsReviewData
    {
        // These are the application's own roles, which Capell never changes when it is a guest in a host's panel.
        throw_if(InstallMode::isEmbedded(), AuthorizationException::class);

        $freshActor = $actor->newQuery()->whereKey($actor->getKey())->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $freshActor instanceof User || ! $freshActor->can('managePermissions', $site)) {
            if ($baseline !== null) {
                $this->stale();
            }

            throw new AuthorizationException;
        }

        $rows = $this->currentRows($site, $lock, $onlyUserId);
        if ($baseline !== null) {
            $this->assertCurrentToken($baseline, $this->fingerprint($rows));
        }

        $userModel = $this->userModelClass();
        $userIds = collect($input->assignments)->map(fn (UserSiteRoleAssignmentData $assignment): int => $assignment->userId)
            ->merge(collect($rows)->pluck('model_id'))->unique()->sort()->values()->all();
        $users = $userModel::query()->whereKey($userIds)->when($lock, fn ($query) => $query->lockForUpdate())->get()
            ->keyBy(fn (User $user): int => (int) $user->getKey());
        $roles = Role::query()->with('permissions')->whereIn('id', collect($rows)->pluck('role_id')
            ->merge(collect($input->assignments)->flatMap(fn (UserSiteRoleAssignmentData $assignment): array => $assignment->roleIds))->unique()->all())
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('id');

        $this->assertAssignmentsExcludeReservedRoles($input, $site);
        $this->assertActorMayChangeMembers($freshActor, $site, $users, $roles, $input, $rows, $newUserId, $givesRole ? $onlyUserId : null);

        $desired = [];
        foreach ($input->assignments as $assignment) {
            if (! $users->has($assignment->userId)) {
                $this->stale();
            }

            foreach ($assignment->roleIds as $roleId) {
                $desired[$assignment->userId . ':' . $roleId] = [$assignment->userId, $roleId];
            }
        }

        ksort($desired);
        $existing = [];
        foreach ($rows as $row) {
            $existing[$row['model_id'] . ':' . $row['role_id']] = [$row['model_id'], $row['role_id']];
        }

        ksort($existing);

        /**
         * @param  array<string, array{int, int}>  $pairs
         * @return list<SitePermissionChangeData>
         */
        $changes = function (array $pairs, bool $revoking) use ($users, $roles, $desired, $freshActor): array {
            $changes = [];
            foreach ($pairs as [$userId, $roleId]) {
                $user = $users->get($userId);
                $role = $roles->get($roleId);
                // Unavailable members can only lose grants. Availability remains
                // part of the fingerprint, so disappearing after review is stale.
                if ((! $user instanceof User && ! $revoking) || ! $role instanceof Role) {
                    $this->stale();
                }

                $retainsRole = collect($desired)->contains(fn (array $pair): bool => $pair[0] === $userId);
                $changes[] = new SitePermissionChangeData(
                    userId: $userId,
                    userName: $user instanceof User
                        ? sprintf('%s <%s>', $user->getAttribute('name'), $user->getAttribute('email'))
                        : __('capell-admin::site_permissions.unavailable_member', ['id' => $userId]),
                    roleId: $roleId,
                    roleName: $role->name,
                    losesSiteAccess: $revoking && $user instanceof User && ! $retainsRole && ! SiteAccess::forActor($user)->isGlobal(),
                    isActor: $userId === (int) $freshActor->getKey(),
                    accountWideRoles: ! $revoking && $user instanceof User ? AccountWideRoles::namesForUser($user) : [],
                );
            }

            return $changes;
        };

        return new SitePermissionsReviewData(
            actorId: (int) $actor->getKey(),
            siteId: (int) $site->getKey(),
            fingerprint: $this->fingerprint([
                (int) $actor->getKey(), (int) $site->getKey(), $rows, $desired,
                $users->map(fn (User $user): array => [$user->getKey(), $user->getAttribute('name'), $user->getAttribute('email'), SiteAccess::forActor($user)->isGlobal()])->sortKeys()->all(),
                $roles->map(fn (Role $role): array => [$role->name, $role->guard_name, $role->getAttribute($this->teamColumn()), $role->permissions->pluck('name')->sort()->values()->all()])->sortKeys()->all(),
            ]),
            additions: $changes(array_diff_key($desired, $existing), false),
            revocations: $changes(array_diff_key($existing, $desired), true),
        );
    }

    public function baseline(Site $site): string
    {
        return Crypt::encryptString($this->fingerprint($this->currentRows($site)));
    }

    /**
     * Nobody hands out more than they hold on this site: each role given must carry only
     * permissions the giver holds here (see RoleGrantGuard).
     *
     * @param  list<int>  $roleIds
     */
    private function refuseRolesBeyondTheActor(User $actor, Site $site, array $roleIds): void
    {
        throw_if(
            $this->rolesBeyondTheActor($actor, $site, Role::query()->whereKey($roleIds)->get())->isNotEmpty(),
            AuthorizationException::class,
        );
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @return Collection<int, Role>
     */
    private function rolesBeyondTheActor(User $actor, Site $site, Collection $roles): Collection
    {
        $grantable = resolve(RoleGrantGuard::class)->grantableOnSite($actor, $site, $roles)->pluck('id')->all();

        return $roles->reject(static fn (Role $role): bool => in_array($role->getKey(), $grantable, true));
    }

    /**
     * @param  callable(): SyncSitePermissionsData  $resolveInput  Called once the site lock is held, so it reads current assignments.
     * @param  list<int>  $givenRoleIds  Roles asked for by name for the one person in $onlyUserId, held already or not.
     */
    private function synchronise(User $actor, Site $site, callable $resolveInput, ?string $confirmationToken = null, ?int $onlyUserId = null, bool $revocationsConfirmed = false, ?int $newUserId = null, array $givenRoleIds = []): SiteAccessGivenData
    {
        [$changed, $given] = DB::transaction(function () use ($actor, $site, $resolveInput, $confirmationToken, $onlyUserId, $revocationsConfirmed, $newUserId, $givenRoleIds): array {
            // Serialise this workflow even when the site currently has no assignments.
            $site->newQuery()->whereKey($site->getKey())->lockForUpdate()->firstOrFail();
            $input = $resolveInput();
            try {
                $review = $this->review($actor, $site, $input, lock: true, onlyUserId: $onlyUserId, newUserId: $newUserId, givesRole: $givenRoleIds !== []);
            } catch (AuthorizationException $authorizationException) {
                if ($confirmationToken !== null) {
                    $this->stale();
                }

                throw $authorizationException;
            }

            if ($confirmationToken !== null) {
                $confirmed = SitePermissionsReviewData::fromConfirmationToken($confirmationToken);
                if (! hash_equals($review->fingerprint, $confirmed->fingerprint)) {
                    $this->stale();
                }
            } elseif ($review->revocations !== [] && ! $revocationsConfirmed) {
                throw ValidationException::withMessages([
                    'assignments' => __('capell-admin::site_permissions.review_required'),
                ]);
            }

            $changed = $this->reconcileRows($site, $input, $onlyUserId);
            $given = array_map(static fn (SitePermissionChangeData $change): array => [$change->userId, $change->roleId], $review->additions);

            if ($onlyUserId !== null) {
                $given = [...$given, ...array_map(static fn (int $roleId): array => [$onlyUserId, $roleId], $givenRoleIds)];
            }

            return [$changed, new SiteAccessGivenData(rolesAdded: $review->additions !== [], signInGiven: $this->letIntoTheAdmin($given))];
        });

        if ($changed) {
            resolve(PermissionRegistrar::class)->forgetCachedPermissions();
            $actor->unsetRelation('roles')->unsetRelation('permissions');
        }

        return $given;
    }

    /**
     * Somebody given a role that works in the admin can sign in to it, whichever screen gave the role.
     * A role that opens nothing there, such as one for reading private pages, lets nobody in.
     *
     * @param  list<array{int, int}>  $given  Each person with a role they are given
     * @return bool Whether anybody was let in who was not before
     */
    private function letIntoTheAdmin(array $given): bool
    {
        if ($given === []) {
            return false;
        }

        $working = RolesThatOpenAdmin::ids();
        $userIds = array_unique(array_map(
            static fn (array $pair): int => $pair[0],
            array_filter($given, static fn (array $pair): bool => in_array($pair[1], $working, true)),
        ));
        $letIn = false;

        foreach ($userIds === [] ? [] : $this->userModelClass()::query()->whereKey($userIds)->get() as $user) {
            $letIn = GrantPanelAccessAction::run($user) || $letIn;
        }

        return $letIn;
    }

    /**
     * A site manager may only attach, or change the roles of, accounts they can
     * already see in the Users resource, and never an account holding an
     * installation-wide role. Otherwise attaching a stranger would create the
     * site overlap that lets a site administrator edit that account. The roles
     * they add or remove carry only permissions they hold on this site themselves,
     * and none of those they add is for their own account.
     *
     * @param  Collection<int, User>  $users
     * @param  Collection<int, Role>  $roles
     * @param  list<array{model_id: int, role_id: int, model_type: string}>  $rows
     * @param  int|null  $newUserId  An account the actor created in this same step, which is no stranger although no site shows it yet.
     * @param  int|null  $givenToId  The one person who is being given a role, checked even when they hold it already.
     */
    private function assertActorMayChangeMembers(User $actor, Site $site, Collection $users, Collection $roles, SyncSitePermissionsData $input, array $rows, ?int $newUserId, ?int $givenToId): void
    {
        if (SiteAccess::forActor($actor)->isGlobal()) {
            return;
        }

        $desired = [];
        foreach ($input->assignments as $assignment) {
            $desired[$assignment->userId] = array_values(array_unique([...($desired[$assignment->userId] ?? []), ...$assignment->roleIds]));
        }

        $existing = [];
        foreach ($rows as $row) {
            $existing[$row['model_id']] = array_values(array_unique([...($existing[$row['model_id']] ?? []), $row['role_id']]));
        }

        $changed = $givenToId === null ? [] : [$givenToId => true];
        $changedRoleIds = [];
        $gains = $changed;
        foreach (array_keys($desired + $existing) as $userId) {
            $before = $existing[$userId] ?? [];
            $after = $desired[$userId] ?? [];
            sort($before);
            sort($after);

            if ($before !== $after) {
                $changed[$userId] = $after !== [];
                $gains += array_diff($after, $before) === [] ? [] : [$userId => true];

                // Roles left on an account that no longer exists give nobody anything.
                if ($users->has($userId)) {
                    $changedRoleIds = [...$changedRoleIds, ...array_diff($after, $before), ...array_diff($before, $after)];
                }
            }
        }

        if ($changed === []) {
            return;
        }

        $attachable = SiteUserVisibility::attachableQuery($this->userModelClass(), $actor)
            ->whereKey(array_keys($changed))
            ->pluck((new ($this->userModelClass()))->getKeyName())
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        foreach ($changed as $userId => $attaching) {
            $user = $users->get($userId);
            // A member who has since been deleted can still lose their grants.
            if (! $user instanceof User && ! $attaching) {
                continue;
            }

            if (($userId !== $newUserId && ! in_array($userId, $attachable, true)) || ($user instanceof User && SiteUserVisibility::isGlobalAccount($user))) {
                throw ValidationException::withMessages([
                    'assignments' => __('capell-admin::site_permissions.user_not_available'),
                ]);
            }
        }

        $beyond = $this->rolesBeyondTheActor($actor, $site, $roles->whereIn('id', $changedRoleIds));

        if ($beyond->isNotEmpty()) {
            throw ValidationException::withMessages([
                'assignments' => __('capell-admin::site_permissions.role_beyond_yours', [
                    'roles' => $beyond->map(static fn (Role $role): string => RoleLabel::label($role->name))->unique()->implode(', '),
                ]),
            ]);
        }

        foreach ($users->only(array_keys($gains)) as $user) {
            resolve(RoleGrantGuard::class)->refuseOwnAccount($actor, $user);
        }
    }

    private function reconcileRows(Site $site, SyncSitePermissionsData $input, ?int $onlyUserId = null): bool
    {
        $userModel = $this->userModelClass();
        $modelType = (new $userModel)->getMorphClass();
        $desired = [];
        foreach ($input->assignments as $assignment) {
            foreach ($assignment->roleIds as $roleId) {
                $desired[$assignment->userId . ':' . $roleId . ':' . $modelType] = [
                    'model_id' => $assignment->userId, 'role_id' => $roleId, 'model_type' => $modelType,
                ];
            }
        }

        $existing = [];
        foreach ($this->currentRows($site, lock: true, onlyUserId: $onlyUserId) as $row) {
            $existing[$row['model_id'] . ':' . $row['role_id'] . ':' . $row['model_type']] = $row;
        }

        // Diff physical rows: a retained FQCN grant must become readable through
        // the current alias, even when an alias pivot already exists for it.
        $removals = array_diff_key($existing, $desired);
        $additions = array_diff_key($desired, $existing);
        $table = $this->modelHasRolesTable();
        $teamColumn = $this->teamColumn();
        foreach ($removals as $row) {
            DB::table($table)
                ->where($teamColumn, $site->getKey())
                ->where('model_type', $row['model_type'])
                ->where('model_id', $row['model_id'])
                ->where('role_id', $row['role_id'])
                ->delete();
        }

        foreach ($additions as $row) {
            DB::table($table)->insert([...$row, $teamColumn => $site->getKey()]);
        }

        return $removals !== [] || $additions !== [];
    }

    /** @return list<array{model_id: int, role_id: int, model_type: string}> */
    private function currentRows(Site $site, bool $lock = false, ?int $onlyUserId = null): array
    {
        $userModel = $this->userModelClass();

        return array_values(DB::table($this->modelHasRolesTable())
            ->where($this->teamColumn(), $site->getKey())
            ->whereIn('model_type', array_values(array_unique([$userModel, (new $userModel)->getMorphClass()])))
            ->when($onlyUserId !== null, fn ($query) => $query->where('model_id', $onlyUserId))
            ->orderBy('model_id')->orderBy('role_id')->orderBy('model_type')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['model_id', 'role_id', 'model_type'])
            ->map(fn (object $row): array => ['model_id' => (int) $row->model_id, 'role_id' => (int) $row->role_id, 'model_type' => (string) $row->model_type])
            ->all());
    }

    /** @param array<mixed> $value */
    private function fingerprint(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    private function assertCurrentToken(string $token, string $fingerprint): void
    {
        try {
            if (hash_equals($fingerprint, Crypt::decryptString($token))) {
                return;
            }
        } catch (DecryptException) {
            // Invalid or altered review tokens have the same recovery as stale ones.
        }

        $this->stale();
    }

    private function stale(): never
    {
        throw ValidationException::withMessages([
            'assignments' => __('capell-admin::site_permissions.stale'),
        ]);
    }

    private function assertAssignmentsExcludeReservedRoles(SyncSitePermissionsData $input, Site $site): void
    {
        $roleIds = collect($input->assignments)
            ->flatMap(fn (UserSiteRoleAssignmentData $assignment): array => $assignment->roleIds)
            ->unique()
            ->values();

        if ($roleIds->isEmpty()) {
            return;
        }

        $validRoleCount = Role::query()
            ->whereKey($roleIds->all())
            ->where('guard_name', 'web')
            ->where(fn ($query) => $query->whereNull($this->teamColumn())->orWhere($this->teamColumn(), $site->getKey()))
            ->count();

        throw_unless($validRoleCount === $roleIds->count(), AuthorizationException::class);

        $reservedRoleSubmitted = Role::query()
            ->whereKey($roleIds->all())
            ->where('name', (string) config('filament-shield.super_admin.name', 'super_admin'))
            ->exists();

        throw_if($reservedRoleSubmitted, AuthorizationException::class);
    }

    private function modelHasRolesTable(): string
    {
        $tableNames = config('permission.table_names', []);

        return is_array($tableNames) && is_string($tableNames['model_has_roles'] ?? null)
            ? $tableNames['model_has_roles']
            : 'model_has_roles';
    }

    private function teamColumn(): string
    {
        $teamColumn = config('permission.column_names.team_foreign_key', 'team_id');

        return is_string($teamColumn) && $teamColumn !== '' ? $teamColumn : 'team_id';
    }

    /**
     * @return class-string<User>
     */
    private function userModelClass(): string
    {
        $userModel = config('auth.providers.users.model', User::class);

        return is_string($userModel) && is_a($userModel, User::class, true) ? $userModel : User::class;
    }
}
