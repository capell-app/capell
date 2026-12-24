<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use BezhanSalleh\FilamentShield\Support\Utils;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Pages\Auth\AcceptInvitation;
use Capell\Admin\Notifications\UserInvitationNotification;
use Capell\Admin\Support\Users\AccountEmail;
use Capell\Admin\Support\Users\AccountQuestionMemo;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Support\Users\RoleGrantGuard;
use Capell\Admin\Support\Users\UserListState;
use Capell\Core\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Emails a pending invitee a fresh set-password link, replacing the earlier
 * invitation token. Used when an invitation expired or went astray.
 */
final class ResendUserInvitationAction
{
    use AsFake;
    use AsObject;

    /**
     * Only for people who have never signed in or set a password (their
     * invitation row survives exactly that long); anyone else uses the normal
     * password reset. The actor must also be able
     * to grant every role the invitee holds now, since accepting activates them.
     */
    public static function canResend(Authenticatable $user, Authenticatable $actor): bool
    {
        if ($user->is($actor)) {
            return false;
        }

        if (! self::mayInvite($actor) || ! Gate::forUser($actor)->allows('update', $user)) {
            return false;
        }

        if (! self::mayHoldInvitation($user) || ! InvitationPasswordBroker::hasPendingInvitation($user)) {
            return false;
        }

        if (! method_exists($user, 'roles')) {
            return false;
        }

        return self::mayGrantHeldRoles($user, $actor);
    }

    public function handle(Authenticatable $user, Authenticatable $actor): void
    {
        throw_unless(self::canResend($user, $actor), AuthorizationException::class);

        $token = InvitationPasswordBroker::broker()->createToken($user);
        $email = (string) $user->getAttribute('email');

        $acceptUrl = AcceptInvitation::acceptUrl($token, $email);

        $user->notify(new UserInvitationNotification(
            acceptUrl: $acceptUrl,
            inviterName: (string) $actor->getAttribute('name'),
            siteName: AccountEmail::siteName($user, $acceptUrl),
            preset: $this->presetFor($user),
            siteUrl: AccountEmail::siteUrl($user),
        )->locale(AccountEmail::locale($user)));
    }

    /**
     * Someone who does not work on every site needs to administer each site the person was invited
     * to, and to hold there what the person's role on it allows. The panel's own sign-in role is
     * the one role every invited person holds on the account.
     */
    private static function mayGrantHeldRoles(Authenticatable $user, Authenticatable $actor): bool
    {
        $guard = resolve(RoleGrantGuard::class);
        $roles = self::heldRoles($user);

        if (InviteUserAction::reachesEverySite($actor)) {
            return $roles->every(static fn (Role $role): bool => $guard->canGrant($actor, $role));
        }

        $roles = $roles->keyBy(static fn (Role $role): int => (int) $role->getKey());

        return self::roleRows($user)->get(['role_id', self::teamColumn() . ' as site_id'])->every(static function (object $row) use ($actor, $roles): bool {
            $role = $roles->get((int) $row->role_id);

            if (! $role instanceof Role) {
                return false;
            }

            if ($row->site_id === null) {
                return $role->name === Utils::getPanelUserRoleName();
            }

            return self::mayGrantOnSite($actor, (int) $row->site_id, $role);
        });
    }

    /** Asked on every row of the Users list, and the same for all of them. */
    private static function mayInvite(Authenticatable $actor): bool
    {
        return AccountQuestionMemo::remember(
            'may-invite',
            [$actor],
            [resolve(PermissionRegistrar::class)->getPermissionsTeamId()],
            static fn (): bool => InviteUserAction::canInvite($actor),
        );
    }

    /** Reads the open invitations once for the whole Users list. Someone who is among them is still looked up themselves. */
    private static function mayHoldInvitation(Authenticatable $user): bool
    {
        $emails = AccountQuestionMemo::remember('open-invitations', [], [], UserListState::pendingInvitationEmails(...));

        return isset($emails[mb_strtolower($user->getEmailForPasswordReset())]);
    }

    private static function mayGrantOnSite(Authenticatable $actor, int $siteId, Role $role): bool
    {
        return AccountQuestionMemo::remember('may-invite-to-site', [$actor], [$siteId, (int) $role->getKey()], static function () use ($actor, $siteId, $role): bool {
            $site = InviteUserAction::administeredSites($actor)->first(static fn (Site $site): bool => (int) $site->getKey() === $siteId);

            return $site instanceof Site && resolve(RoleGrantGuard::class)->grantableOnSite($actor, $site, new Collection([$role]))->isNotEmpty();
        });
    }

    /**
     * Every role the person holds, on the account and on any site, whichever site is selected.
     *
     * @return Collection<int, Role>
     */
    private static function heldRoles(Authenticatable $user): Collection
    {
        return Role::query()->whereIn('id', self::roleRows($user)->select('role_id'))->get();
    }

    private static function roleRows(Authenticatable $user): Builder
    {
        return DB::table((string) config('permission.table_names.model_has_roles', 'model_has_roles'))
            ->whereIn('model_type', array_values(array_unique([$user::class, $user->getMorphClass()])))
            ->where('model_id', $user->getKey());
    }

    private static function teamColumn(): string
    {
        return (string) config('permission.column_names.team_foreign_key', 'team_id');
    }

    /** The one default role they hold, wherever they hold it; none when it differs from site to site. */
    private function presetFor(Authenticatable $user): ?RolePreset
    {
        $presets = self::heldRoles($user)
            ->map(static fn (Role $role): ?RolePreset => RolePreset::forRoleName($role->name))
            ->filter()
            ->unique(static fn (RolePreset $preset): string => $preset->value);

        return $presets->count() === 1 ? $presets->first() : null;
    }
}
