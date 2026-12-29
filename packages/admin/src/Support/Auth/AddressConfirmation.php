<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Auth;

use Capell\Admin\Support\Users\SuperAdminProtection;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;

/** The rules every step of an address confirmation link shares: who it is for, who may send it and what it is good for. */
final class AddressConfirmation
{
    public const int EXPIRES_IN_MINUTES = 60;

    /** How many links one account may send, and one address may receive, within the minutes below. */
    public const int MAX_LINKS = 3;

    public const int LIMIT_MINUTES = 15;

    /** Whether this person's address waits for confirmation. An application may keep no confirmed date at all. */
    public static function isWaiting(?Model $person): bool
    {
        return $person instanceof Authenticatable
            && filled($person->getAttribute('email'))
            && resolve(RuntimeSchemaState::class)->hasColumn($person->getTable(), 'email_verified_at')
            && $person->getAttribute('email_verified_at') === null;
    }

    public static function maySend(?Authenticatable $actor, ?Model $person): bool
    {
        return $actor instanceof Authenticatable
            && $person instanceof Model
            && method_exists($person, 'notify')
            && self::isWaiting($person)
            && (SuperAdminProtection::isOwnAccount($actor, $person) || Gate::forUser($actor)->allows('update', $person));
    }

    public static function cacheKey(string $personId): string
    {
        return 'capell-admin:address-confirmation:' . hash('sha256', $personId);
    }

    /**
     * What a sent link counts for: the account that sends it and the address that receives it.
     *
     * @return list<string>
     */
    public static function limitKeys(Authenticatable $actor, Model $person): array
    {
        $id = $actor->getAuthIdentifier();
        $address = $person->getAttribute('email');

        return [
            'capell-admin:address-confirmation:sender:' . hash('sha256', $actor::class . '|' . (is_scalar($id) ? (string) $id : '')),
            'capell-admin:address-confirmation:address:' . hash('sha256', is_string($address) ? self::normalised($address) : ''),
        ];
    }

    /** Ties a link to the one address it was sent to. */
    public static function fingerprint(#[SensitiveParameter] string $token, Model $person): string
    {
        $key = config('app.key');
        $address = $person->getAttribute('email');

        throw_unless(is_string($key) && $key !== '' && is_string($address), LogicException::class, 'A confirmation link needs an application key and an address.');

        return hash_hmac('sha256', $token . '|' . self::normalised($address), $key);
    }

    private static function normalised(string $address): string
    {
        return Str::lower(trim($address));
    }
}
