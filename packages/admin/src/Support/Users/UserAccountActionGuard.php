<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Admin\Enums\AdminLoginLinkRefusal;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Support\Impersonation\ImpersonationCeiling;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Who may send someone a sign-in link, hand one over, or force a password reset. All three change how
 * another account is entered, so the actor must be able to edit the person and sit at or above them:
 * an editor can never reach a super admin's account this way. Handing over a link is the same power as
 * acting as the person, so it also asks for the impersonation permission.
 */
final class UserAccountActionGuard
{
    public static function canManage(?Authenticatable $actor, mixed $user): bool
    {
        return $actor instanceof Authenticatable
            && $user instanceof Authenticatable
            && ! self::isSameAccount($actor, $user)
            && Gate::forUser($actor)->allows('update', $user)
            && resolve(ImpersonationCeiling::class)->permits($actor, $user);
    }

    public static function canHandOverLink(?Authenticatable $actor, mixed $user): bool
    {
        return $actor instanceof Authenticatable
            && self::canManage($actor, $user)
            && $user instanceof Authenticatable
            && method_exists($user, 'canBeImpersonated')
            && $user->canBeImpersonated($actor)
            && method_exists($actor, 'canImpersonate')
            && $actor->canImpersonate();
    }

    /** Why this person cannot be given a sign-in link, or null when they can. */
    public static function signInLinkRefusal(Authenticatable $user): ?string
    {
        if (! AdminLoginLinks::enabled()) {
            return (string) __('capell-admin::users_list.account_actions.links_off');
        }

        try {
            $refusal = AdminLoginLinks::refusalFor($user, AdminLoginLinks::panel());
        } catch (Throwable) {
            return (string) __('capell-admin::users_list.account_actions.links_off');
        }

        return $refusal instanceof AdminLoginLinkRefusal ? $refusal->message() : null;
    }

    private static function isSameAccount(Authenticatable $actor, Authenticatable $user): bool
    {
        return $actor->getAuthIdentifier() === $user->getAuthIdentifier() && $actor::class === $user::class;
    }
}
