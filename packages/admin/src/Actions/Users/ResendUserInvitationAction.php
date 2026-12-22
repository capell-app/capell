<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Filament\Pages\Auth\AcceptInvitation;
use Capell\Admin\Notifications\UserInvitationNotification;
use Capell\Admin\Support\Users\AccountEmail;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Support\Users\RoleGrantGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\Models\Role;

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

        if (! InviteUserAction::canInvite($actor) || ! Gate::forUser($actor)->allows('update', $user)) {
            return false;
        }

        if (! InvitationPasswordBroker::hasPendingInvitation($user)) {
            return false;
        }

        if (! method_exists($user, 'roles')) {
            return false;
        }

        return self::heldRoles($user)->every(static fn (Role $role): bool => resolve(RoleGrantGuard::class)->canGrant($actor, $role));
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
        )->locale(AccountEmail::locale($user)));
    }

    /**
     * Every role the person holds, on the account and on any site, whichever site is selected.
     *
     * @return Collection<int, Role>
     */
    private static function heldRoles(Authenticatable $user): Collection
    {
        $pivot = (string) config('permission.table_names.model_has_roles', 'model_has_roles');

        return Role::query()->whereIn('id', DB::table($pivot)
            ->whereIn('model_type', array_values(array_unique([$user::class, $user->getMorphClass()])))
            ->where('model_id', $user->getKey())
            ->select('role_id'))->get();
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
