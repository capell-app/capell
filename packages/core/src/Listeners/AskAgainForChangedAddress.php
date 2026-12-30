<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Support\Database\RuntimeSchemaState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A changed address is confirmed again. */
final readonly class AskAgainForChangedAddress
{
    private const string ADDRESS = 'email';

    private const string CONFIRMED_AT = 'email_verified_at';

    public function __construct(private RuntimeSchemaState $schema) {}

    public function handle(Model $user): void
    {
        if (! $user->isDirty(self::ADDRESS) || $this->sameAddress($user)) {
            return;
        }

        // The same save confirms the new address, for example when its owner followed a link sent to it.
        if ($user->isDirty(self::CONFIRMED_AT) && $user->getAttribute(self::CONFIRMED_AT) !== null) {
            return;
        }

        if (! array_key_exists(self::CONFIRMED_AT, $user->getAttributes())
            && ! $this->schema->hasColumn($user->getTable(), self::CONFIRMED_AT)) {
            return;
        }

        $user->setAttribute(self::CONFIRMED_AT, null);
    }

    private function sameAddress(Model $user): bool
    {
        return $this->plain($user->getRawOriginal(self::ADDRESS)) === $this->plain($user->getAttribute(self::ADDRESS));
    }

    private function plain(mixed $address): string
    {
        return is_scalar($address) ? Str::lower(trim((string) $address)) : '';
    }
}
