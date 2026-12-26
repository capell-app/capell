<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * What a row about a person says they may not do or do not want: a block, a suspension, an opt-out.
 *
 * Where a record is there twice, either row can say it, and it holds for the one that is kept. Columns are known by
 * the names Capell's tables and extensions use for this, so a new table that follows them is covered.
 */
final class StoredPeopleLimits
{
    /** A date in "blocked_at" or "reply_notifications_disabled_at" says since when. */
    private const string SINCE = '/(^|_)(blocked|suspended|banned|muted|locked|disabled|deactivated|revoked|unsubscribed|opted_out|objected)_at$/';

    /** @var list<string> */
    private const array SAID_BY_YES = ['blocked', 'suspended', 'banned', 'muted', 'locked', 'disabled', 'unsubscribed', 'opted_out'];

    /** @var list<string> */
    private const array SAID_BY_NO = ['subscribed', 'opted_in', 'active', 'enabled'];

    /** @var list<string> */
    private const array STATUSES = ['blocked', 'suspended', 'banned', 'disabled', 'deactivated', 'revoked', 'archived', 'unsubscribed', 'opted_out'];

    /** Choices kept together in one column, such as which emails somebody wants from the customer portal. */
    private const string CHOICES = 'preferences';

    /**
     * @param  array<string, mixed>  $dropped
     * @param  array<string, mixed>  $kept
     * @return array<string, mixed> what to write to the row that is kept
     */
    public static function carriedOver(array $dropped, array $kept): array
    {
        $limits = array_filter(
            $dropped,
            static fn (mixed $value, string $column): bool => array_key_exists($column, $kept)
                && self::isLimit($column, $value)
                && ! self::isLimit($column, $kept[$column]),
            ARRAY_FILTER_USE_BOTH,
        );
        $choices = array_key_exists(self::CHOICES, $kept) ? self::withEachNo($dropped[self::CHOICES] ?? null, $kept[self::CHOICES]) : null;

        return $choices === null ? $limits : [...$limits, self::CHOICES => $choices];
    }

    /** The choices of the row that is kept, with each "no" of the other one. Null when that changes nothing. */
    private static function withEachNo(mixed $dropped, mixed $kept): ?string
    {
        $other = self::choices($dropped);

        if ($other === null) {
            return null;
        }

        $own = $kept === null ? ['values' => [], 'encrypted' => $other['encrypted']] : self::choices($kept);

        // What cannot be read stays as it is.
        if ($own === null) {
            return null;
        }

        $refused = array_filter(
            $other['values'],
            static fn (mixed $choice, int|string $name): bool => $choice === false && ($own['values'][$name] ?? null) !== false,
            ARRAY_FILTER_USE_BOTH,
        );

        if ($refused === []) {
            return null;
        }

        $values = json_encode(array_replace($own['values'], $refused), JSON_THROW_ON_ERROR);

        return $own['encrypted'] ? Crypt::encryptString($values) : $values;
    }

    /** @return array{values: array<array-key, mixed>, encrypted: bool}|null */
    private static function choices(mixed $stored): ?array
    {
        if (! is_string($stored)) {
            return null;
        }

        $values = json_decode($stored, true);

        if (is_array($values)) {
            return ['values' => $values, 'encrypted' => false];
        }

        try {
            $values = json_decode(Crypt::decryptString($stored), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($values) ? ['values' => $values, 'encrypted' => true] : null;
    }

    private static function isLimit(string $column, mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        $flag = str_starts_with($column, 'is_') ? substr($column, 3) : $column;

        return match (true) {
            preg_match(self::SINCE, $column) === 1 => true,
            in_array($flag, self::SAID_BY_YES, true) => (bool) $value,
            in_array($flag, self::SAID_BY_NO, true) => ! (bool) $value,
            $column === 'status' => in_array($value, self::STATUSES, true),
            default => false,
        };
    }
}
