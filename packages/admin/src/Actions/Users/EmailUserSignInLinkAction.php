<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Actions\Auth\IssueAdminLoginLinkAction;
use Capell\Admin\Notifications\AdminLoginLinkNotification;
use Capell\Admin\Support\Auth\AccountLinkAddress;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Support\Users\AccountEmail;
use Capell\Admin\Support\Users\UserAccountActionGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/** Emails the person a one-time sign-in link. Only their own inbox receives it. */
final class EmailUserSignInLinkAction
{
    use AsFake;
    use AsObject;

    public function handle(Authenticatable $user, Authenticatable $actor): void
    {
        throw_unless(UserAccountActionGuard::canManage($actor, $user), AuthorizationException::class);
        throw_if(UserAccountActionGuard::signInLinkRefusal($user) !== null, RuntimeException::class, 'This person cannot be given a sign-in link.');
        throw_unless(method_exists($user, 'notify') && filled($user->getAttribute('email')), RuntimeException::class, 'This person has no email address.');

        $url = resolve(AccountLinkAddress::class)->trusted(IssueAdminLoginLinkAction::run($user, AdminLoginLinks::panel()));

        $notification = new AdminLoginLinkNotification($url, (string) $actor->getAttribute('name'));
        $user->notify($user instanceof Model ? $notification->locale(AccountEmail::locale($user)) : $notification);

        if ($actor instanceof Model && $user instanceof Model) {
            activity('support')
                ->event('sign_in_link_emailed')
                ->causedBy($actor)
                ->performedOn($user)
                ->log((string) __('capell-admin::users_list.account_actions.email_link.logged'));
        }
    }
}
