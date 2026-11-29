<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

/**
 * A hostname as the activity counter stores it: lowercase letters, digits, hyphens and dots
 * (punycode for international names), each label at most 63 characters and the whole name at
 * most 253. It never carries a port, path, query, `@` or space, so it cannot hold more than
 * the name of a site.
 */
final class ActivityHostName
{
    /** The hostname pattern, anchored at its end; prefix it with `\A` or a literal to use it. */
    public const string PATTERN = '(?=[a-z0-9.-]{1,253}\z)' . self::LABEL . '(?:\.' . self::LABEL . ')*\z';

    private const string LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    public static function isValid(string $host): bool
    {
        return preg_match('~\A' . self::PATTERN . '~', $host) === 1;
    }

    /** The host lowercased, as a browser reports it, or null when it is not a valid hostname. */
    public static function normalise(mixed $host): ?string
    {
        if (! is_string($host)) {
            return null;
        }

        $host = strtolower($host);

        return self::isValid($host) ? $host : null;
    }
}
