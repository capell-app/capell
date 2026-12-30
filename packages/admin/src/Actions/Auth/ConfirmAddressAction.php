<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Auth;

use Capell\Admin\Support\Auth\AddressConfirmation;
use Capell\Admin\Support\Auth\AdminLoginLinks;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use SensitiveParameter;

/**
 * Checks a confirmation link and, when asked to, uses it up. It is good once, for an hour, while it is the newest
 * one and the person still has the address it was sent to. It confirms that address and signs nobody in.
 *
 * @method static bool run(string $personId, string $token, bool $confirm = true)
 */
final class ConfirmAddressAction
{
    use AsFake;
    use AsObject;

    public function handle(string $personId, #[SensitiveParameter] string $token, bool $confirm = true): bool
    {
        if ($personId === '' || $token === '') {
            return false;
        }

        $person = AdminLoginLinks::userProvider(AdminLoginLinks::panel())->retrieveById($personId);

        if (! $person instanceof Model || ! $this->isGood($person, $token)) {
            return false;
        }

        if (! $confirm) {
            return true;
        }

        $confirmed = DB::connection($person->getConnectionName())->transaction(function () use ($person, $token): ?Model {
            // Read again under a lock, so an address changed at this moment is not the one confirmed.
            $current = $person->newQuery()->lockForUpdate()->find($person->getKey());

            if (! $current instanceof Model || ! $this->isGood($current, $token)) {
                return null;
            }

            Cache::forget(AddressConfirmation::cacheKey((string) $current->getKey()));
            $current->forceFill(['email_verified_at' => now()])->save();

            return $current;
        });

        if ($confirmed instanceof MustVerifyEmail) {
            event(new Verified($confirmed));
        }

        return $confirmed instanceof Model;
    }

    private function isGood(Model $person, #[SensitiveParameter] string $token): bool
    {
        $issued = Cache::get(AddressConfirmation::cacheKey((string) $person->getKey()));

        return AddressConfirmation::isWaiting($person)
            && is_array($issued)
            && is_string($issued['fingerprint'] ?? null)
            && is_int($issued['expires_at'] ?? null)
            && now()->getTimestamp() < $issued['expires_at']
            && hash_equals($issued['fingerprint'], AddressConfirmation::fingerprint($token, $person));
    }
}
