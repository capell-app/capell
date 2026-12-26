<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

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

    /**
     * @param  array<string, mixed>  $dropped
     * @param  array<string, mixed>  $kept
     * @return array<string, mixed> what to write to the row that is kept
     */
    public static function carriedOver(array $dropped, array $kept): array
    {
        return array_filter(
            $dropped,
            static fn (mixed $value, string $column): bool => array_key_exists($column, $kept)
                && self::isLimit($column, $value)
                && ! self::isLimit($column, $kept[$column]),
            ARRAY_FILTER_USE_BOTH,
        );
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
