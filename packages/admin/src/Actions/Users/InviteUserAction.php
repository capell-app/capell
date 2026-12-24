<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Data\Users\UserInvitationData;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Pages\Auth\AcceptInvitation;
use Capell\Admin\Notifications\UserInvitationNotification;
use Capell\Admin\Support\Users\AccountEmail;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Support\Users\RoleGrantGuard;
use Capell\Admin\Support\Users\SiteUserVisibility;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Role;

/**
 * Creates an account for someone, gives them a role preset and emails them a
 * link to choose their own password. The owner never sets or sees a password.
 */
final class InviteUserAction
{
    use AsFake;
    use AsObject;

    /** Someone who works on every site invites people to any of them; everyone else only to the sites they administer. */
    public static function canInvite(Authenticatable $actor): bool
    {
        return self::reachesEverySite($actor)
            ? self::mayCreateUsers($actor)
            : self::administeredSites($actor)->isNotEmpty();
    }

    public static function reachesEverySite(Authenticatable $actor): bool
    {
        return SiteAccess::forActor($actor)->isGlobal();
    }

    /**
     * The sites where someone who does not work on every site may create users and give access.
     * Each site is asked about under the roles they hold there, whichever site is selected.
     *
     * @return Collection<int, Site>
     */
    public static function administeredSites(Authenticatable $actor): Collection
    {
        // An embedded install leaves accounts to the host application.
        if (InstallMode::isEmbedded()) {
            return new Collection;
        }

        return SiteAccess::forActor($actor, acrossAssignedSites: true)->query(Site::class)
            ->orderBy('name')
            ->get()
            ->filter(static fn (Site $site): bool => PermissionTeamContext::run(
                $site->getKey(),
                static fn (): bool => self::mayCreateUsers($actor) && Gate::forUser($actor)->allows('managePermissions', $site),
                $actor,
            ))
            ->values();
    }

    /**
     * The sites among those they administer where this person may give this role: every permission
     * the role carries is one they hold on that site themselves; see RoleGrantGuard.
     *
     * @return array<int, string> site id => name
     */
    public static function siteOptionsFor(Authenticatable $actor, RolePreset $preset): array
    {
        return self::sitesWhereGrantable($actor, self::administeredSites($actor), self::roleFor($preset))
            ->mapWithKeys(static fn (Site $site): array => [(int) $site->getKey() => (string) $site->name])
            ->all();
    }

    /**
     * The actor may only hand out a preset whose every current permission they
     * hold themselves; see RoleGrantGuard.
     */
    public static function canGrantPreset(Authenticatable $actor, RolePreset $preset): bool
    {
        return in_array($preset, self::grantablePresets($actor), true);
    }

    /**
     * @return list<RolePreset>
     */
    public static function grantablePresets(Authenticatable $actor): array
    {
        if (! self::reachesEverySite($actor)) {
            $sites = self::administeredSites($actor);

            return $sites->isEmpty() ? [] : array_values(array_filter(
                RolePreset::cases(),
                static fn (RolePreset $preset): bool => self::sitesWhereGrantable($actor, $sites, self::roleFor($preset))->isNotEmpty(),
            ));
        }

        if (! self::mayCreateUsers($actor)) {
            return [];
        }

        return array_values(array_filter(
            RolePreset::cases(),
            static fn (RolePreset $preset): bool => resolve(RoleGrantGuard::class)->canGrant($actor, self::roleFor($preset)),
        ));
    }

    /**
     * Whether the actor could hand out at least one preset, without writing anything: a preset
     * whose role is not created yet is skipped, where grantablePresets() would create it.
     * For read-only callers such as the admin search box.
     */
    public static function hasGrantablePreset(Authenticatable $actor): bool
    {
        if (self::reachesEverySite($actor)) {
            return self::mayCreateUsers($actor);
        }

        $sites = self::administeredSites($actor);

        if ($sites->isEmpty()) {
            return false;
        }

        $guardName = (string) config('auth.defaults.guard', 'web');
        $roles = Role::query()
            ->whereIn('name', array_map(static fn (RolePreset $preset): string => $preset->roleName(), RolePreset::cases()))
            ->where('guard_name', $guardName)
            ->get();

        return $roles->contains(static fn (Role $role): bool => self::sitesWhereGrantable($actor, $sites, $role)->isNotEmpty());
    }

    /**
     * Matches sign-in, which treats addresses that differ only in case as the
     * same person.
     *
     * @param  class-string<Authenticatable>  $userModel
     */
    public static function emailIsTaken(string $userModel, string $email): bool
    {
        return $userModel::query()
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])
            ->exists();
    }

    public static function roleFor(RolePreset $preset): Role
    {
        $guardName = (string) config('auth.defaults.guard', 'web');
        $role = Role::query()
            ->where('name', $preset->roleName())
            ->where('guard_name', $guardName)
            ->first();

        if ($role instanceof Role) {
            return $role;
        }

        SeedRolePresetRolesAction::run(syncExisting: false);

        return Role::query()
            ->where('name', $preset->roleName())
            ->where('guard_name', $guardName)
            ->firstOrFail();
    }

    public function handle(UserInvitationData $invitation, Authenticatable $actor): Authenticatable
    {
        /** @var class-string<Authenticatable> $userModel */
        $userModel = config('auth.providers.users.model');

        throw_unless(self::canInvite($actor), AuthorizationException::class);

        $role = self::roleFor($invitation->preset);
        $siteIds = $this->authorisedSiteIds($invitation, $actor, $role);

        if (self::emailIsTaken($userModel, $invitation->email)) {
            throw ValidationException::withMessages([
                'email' => $this->maySeeAccount($userModel, $invitation->email, $actor)
                    ? __('capell-admin::invitations.validation.email_taken')
                    : __('capell-admin::invitations.validation.email_unavailable'),
            ]);
        }

        /** @var Authenticatable&CanResetPassword $user */
        $user = DB::transaction(function () use ($userModel, $invitation, $role, $actor, $siteIds): Model {
            $user = new $userModel;
            $user->forceFill([
                'name' => $invitation->name,
                'email' => $invitation->email,
                // Unusable until the invitee chooses their own password.
                'password' => Hash::make(Str::random(64)),
            ])->save();

            if ($siteIds === []) {
                // There is no site to give the role on yet, so record it on the account alone.
                resolve(UserAccess::class)->assign($user, $role);
            } else {
                // Given site by site, because an account-wide role opens no site: only a super admin
                // has every site. The grant checks the inviter on each site before writing anything.
                GrantUserSiteAccessAction::run(
                    $actor,
                    $user,
                    array_map(static fn (int $siteId): array => ['site_id' => $siteId, 'role_ids' => [(int) $role->getKey()]], $siteIds),
                    newAccount: true,
                );
            }

            // Shield admits people to the panel through this role, and its assign-on-create hook is off by default.
            GrantPanelAccessAction::run($user, $role->guard_name);

            return $user;
        });

        $token = InvitationPasswordBroker::broker()->createToken($user);

        $acceptUrl = AcceptInvitation::acceptUrl($token, $invitation->email);

        $user->notify(new UserInvitationNotification(
            acceptUrl: $acceptUrl,
            inviterName: (string) $actor->getAttribute('name'),
            siteName: AccountEmail::siteName($user, $acceptUrl),
            preset: $invitation->preset,
            siteUrl: AccountEmail::siteUrl($user),
        )->locale(AccountEmail::locale($user)));

        return $user;
    }

    /**
     * Whether the actor may create accounts, under the roles of the site that is selected.
     * In a host's panel accounts are the host's to make; Capell's roles are given on PeoplePage.
     */
    private static function mayCreateUsers(Authenticatable $actor): bool
    {
        $userModel = config('auth.providers.users.model');

        return ! InstallMode::isEmbedded() && is_string($userModel) && Gate::forUser($actor)->allows('create', $userModel);
    }

    /**
     * @param  Collection<int, Site>  $sites
     * @return Collection<int, Site>
     */
    private static function sitesWhereGrantable(Authenticatable $actor, Collection $sites, Role $role): Collection
    {
        $guard = resolve(RoleGrantGuard::class);

        return $sites->filter(static fn (Site $site): bool => $guard->grantableOnSite($actor, $site, new Collection([$role]))->isNotEmpty())->values();
    }

    /**
     * The sites to give the role on. Everything the request names is checked here, whatever the
     * form offered. Naming no site means every site, so only someone who works on every site may.
     *
     * @return list<int>
     */
    private function authorisedSiteIds(UserInvitationData $invitation, Authenticatable $actor, Role $role): array
    {
        if (self::reachesEverySite($actor)) {
            throw_unless(resolve(RoleGrantGuard::class)->canGrant($actor, $role), AuthorizationException::class);

            return $invitation->siteIds === [] ? $this->everySiteId($actor) : $invitation->siteIds;
        }

        $allowed = array_keys(self::siteOptionsFor($actor, $invitation->preset));

        throw_if($invitation->siteIds === [] || array_diff($invitation->siteIds, $allowed) !== [], AuthorizationException::class);

        return $invitation->siteIds;
    }

    /**
     * Whether the actor can already find the person with this address in the Users list, on any
     * site they administer. Anyone else's account is not described to them.
     *
     * @param  class-string<Authenticatable>  $userModel
     */
    private function maySeeAccount(string $userModel, string $email, Authenticatable $actor): bool
    {
        if (self::reachesEverySite($actor)) {
            return true;
        }

        return self::administeredSites($actor)->contains(static fn (Site $site): bool => PermissionTeamContext::run(
            $site->getKey(),
            static fn (): bool => SiteUserVisibility::scope($userModel::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))]), $actor)->exists(),
            $actor,
        ));
    }

    /**
     * Every site the inviter can open at this moment, which for someone who works on every
     * site is every site there is. Read when the invitation is sent, while the inviter's own
     * access can still be checked; a site made later is given from the person's page.
     *
     * @return list<int>
     */
    private function everySiteId(Authenticatable $actor): array
    {
        return array_values(SiteAccess::forActor($actor, acrossAssignedSites: true)->query(Site::class)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }
}
