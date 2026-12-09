<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Users;

use Capell\Admin\Notifications\TwoFactorReminderNotification;
use Capell\Admin\Support\Users\InvitationPasswordBroker;
use Capell\Admin\Support\Users\UserListState;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Emails the chosen people who sign in without two-factor a reminder to turn
 * it on. Everyone else in the selection is skipped: people who already use
 * it, people who have not accepted their invitation, people the actor may not
 * edit, and anyone reminded in the last day.
 */
final class SendTwoFactorRemindersAction
{
    use AsFake;
    use AsObject;

    public const int REMIND_EVERY_SECONDS = 86_400;

    public static function rateLimitKey(Model $user): string
    {
        return 'capell-admin:two-factor-reminder:' . $user->getMorphClass() . ':' . $user->getKey();
    }

    /**
     * @param  iterable<mixed>  $users
     * @return int how many reminders were sent
     */
    public function handle(iterable $users, Authenticatable $actor): int
    {
        $panel = Filament::getCurrentOrDefaultPanel();
        $sent = 0;

        foreach ($users as $user) {
            if (! $user instanceof Authenticatable) {
                continue;
            }

            if (! $this->shouldRemind($user, $actor)) {
                continue;
            }

            $sent += (int) RateLimiter::attempt(
                self::rateLimitKey($user),
                1,
                function () use ($user, $actor, $panel): void {
                    $reminder = new TwoFactorReminderNotification(
                        url: $this->urlFor($panel),
                        opensProfile: $panel instanceof Panel && $panel->hasProfile(),
                        requesterName: (string) $actor->getAttribute('name'),
                        siteName: (string) config('app.name'),
                    );

                    // A model with its own locale preference keeps it; otherwise use the admin language the person chose.
                    if (! $user instanceof HasLocalePreference) {
                        $reminder->locale(ResolveAdminLocaleForUserAction::run($user));
                    }

                    $user->notify($reminder);
                },
                self::REMIND_EVERY_SECONDS,
            );
        }

        return $sent;
    }

    private function shouldRemind(Authenticatable $user, Authenticatable $actor): bool
    {
        return UserListState::tracksTwoFactor($user)
            && ! UserListState::hasTwoFactor($user)
            && filled($user->getAttribute('email'))
            && Gate::forUser($actor)->allows('update', $user)
            && ! InvitationPasswordBroker::hasPendingInvitation($user);
    }

    private function urlFor(?Panel $panel): string
    {
        if (! $panel instanceof Panel) {
            return url('/');
        }

        return $panel->getProfileUrl() ?? $panel->getUrl() ?? url($panel->getPath());
    }
}
