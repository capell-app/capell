<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Auth;

use Capell\Admin\Filament\Pages\Auth\ConfirmAddress;
use Capell\Admin\Notifications\ConfirmAddressNotification;
use Capell\Admin\Support\Auth\AccountLinkAddress;
use Capell\Admin\Support\Auth\AddressConfirmation;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Capell\Admin\Support\Users\AccountEmail;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Emails a person a link that confirms the address they have now. Only the newest link works, and only the inbox
 * of that address receives it. An account sends a few links in a while, and an address receives a few.
 *
 * @method static ?int run(Model $person, Authenticatable $actor)
 */
final class SendAddressConfirmationLinkAction
{
    use AsFake;
    use AsObject;

    /** @return int|null Seconds until the next link can be sent, or null when this one was. */
    public function handle(Model $person, Authenticatable $actor): ?int
    {
        throw_unless(AddressConfirmation::maySend($actor, $person), AuthorizationException::class);

        // Asked before a new link is made, so the one that was sent last goes on working.
        $wait = $this->secondsToWait(AddressConfirmation::limitKeys($actor, $person));

        if ($wait !== null) {
            return $wait;
        }

        $id = (string) $person->getKey();
        $token = bin2hex(random_bytes(32));
        $expiresAt = now()->addMinutes(AddressConfirmation::EXPIRES_IN_MINUTES);

        Cache::put(AddressConfirmation::cacheKey($id), [
            'fingerprint' => AddressConfirmation::fingerprint($token, $person),
            'expires_at' => $expiresAt->getTimestamp(),
        ], $expiresAt);

        $url = resolve(AccountLinkAddress::class)->trusted(URL::temporarySignedRoute(
            AdminLoginLinks::panel()->generateRouteName(ConfirmAddress::ROUTE_NAME),
            $expiresAt,
            ['user' => $id, 'token' => $token],
        ));

        Notification::send($person, new ConfirmAddressNotification($url)->locale(AccountEmail::locale($person)));

        if ($actor instanceof Model) {
            activity('support')
                ->event('address_confirmation_link_emailed')
                ->causedBy($actor)
                ->performedOn($person)
                ->log((string) __('capell-admin::address_confirmation.send.logged'));
        }

        return null;
    }

    /** @param list<string> $keys */
    private function secondsToWait(array $keys): ?int
    {
        $full = array_filter($keys, static fn (string $key): bool => RateLimiter::tooManyAttempts($key, AddressConfirmation::MAX_LINKS));

        if ($full === []) {
            // Counted before it is sent, so two presses at the same moment are two.
            $full = array_filter($keys, static fn (string $key): bool => RateLimiter::hit($key, AddressConfirmation::LIMIT_MINUTES * 60) > AddressConfirmation::MAX_LINKS);
        }

        return $full === [] ? null : max(1, ...array_map(RateLimiter::availableIn(...), array_values($full)));
    }
}
