<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

/**
 * The bucket subject for a request the site answered with its not-found page: the requested
 * path, without its query string or trailing slash.
 *
 * Anyone can request any path, and the counter runs without consent, so a path is kept only
 * when it has the plain shape of a page address, and anything else counts under
 * {@see ActivitySource::OTHER}. This is an allowlist: a path is never kept for not matching a
 * known bad shape, only for matching the good one, so a new kind of token or number cannot
 * slip through. The day's total stays true while an unusual address is never stored.
 *
 * A kept path has at most {@see self::MAX_SEGMENTS} segments of at most
 * {@see self::MAX_SEGMENT_LENGTH} characters. Every segment is parts joined by single hyphens,
 * each part either a lowercase word of at most 20 letters optionally ending in up to 4 digits
 * (`page`, `v2`, `report2024`) or up to 4 digits alone (`10` in `top-10-tips`), with at most
 * one all-digit part per segment. The whole path holds at most {@see self::MAX_DIGITS} digits,
 * counting digits inside words. A path with three or more all-digit segments has the shape of
 * a date and is not kept, so `1990-01-01`, `1990/01/01` and `07700-900-123` count as other.
 * Capitals, `_`, `.`, `@`, `%` and every other character are not kept.
 */
final class ActivityNotFoundSubject
{
    /**
     * The most distinct paths one site and language may gather in a five-minute bucket. Real
     * broken links stay well inside it; it stops a flood of invented paths from adding rows
     * without end. Paths beyond it count under {@see ActivitySource::OTHER}.
     */
    public const int MAX_PATHS_PER_BUCKET = 100;

    public const int MAX_SEGMENTS = 8;

    public const int MAX_SEGMENT_LENGTH = 60;

    /** The most all-digit segments a kept path may have; three looks like a date. */
    private const int MAX_NUMERIC_SEGMENTS = 2;

    /** The most digits a kept path may hold in all; more could be a phone or account number. */
    private const int MAX_DIGITS = 6;

    private const string WORD = '[a-z]{1,20}[0-9]{0,4}';

    private const string NUMBER = '[0-9]{1,4}';

    /** The key to count a requested path under: the path itself, or other when it is not plainly a page address. */
    public static function storableKey(string $path): string
    {
        $path = explode('?', $path, 2)[0];

        if ($path === '/') {
            return '/';
        }

        $path = rtrim($path, '/');

        if (! str_starts_with($path, '/')) {
            return ActivitySource::OTHER;
        }

        $segments = explode('/', substr($path, 1));

        if (count($segments) > self::MAX_SEGMENTS) {
            return ActivitySource::OTHER;
        }

        $numeric = 0;

        foreach ($segments as $segment) {
            if (strlen($segment) > self::MAX_SEGMENT_LENGTH || ! self::isPlainSegment($segment)) {
                return ActivitySource::OTHER;
            }

            if (preg_match('~\A' . self::NUMBER . '\z~', $segment) === 1) {
                $numeric++;
            }
        }

        if (preg_match_all('~\d~', $path) > self::MAX_DIGITS) {
            return ActivitySource::OTHER;
        }

        return $numeric > self::MAX_NUMERIC_SEGMENTS ? ActivitySource::OTHER : $path;
    }

    /** Parts joined by single hyphens, each a word or a short number, with at most one number. */
    private static function isPlainSegment(string $segment): bool
    {
        $numbers = 0;

        foreach (explode('-', $segment) as $part) {
            if (preg_match('~\A' . self::NUMBER . '\z~', $part) === 1) {
                $numbers++;

                continue;
            }

            if (preg_match('~\A' . self::WORD . '\z~', $part) !== 1) {
                return false;
            }
        }

        return $numbers <= 1;
    }
}
