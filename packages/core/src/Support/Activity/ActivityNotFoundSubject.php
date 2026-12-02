<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

/**
 * The bucket subject for a request the site answered with its not-found page: the requested
 * path, without its query string.
 *
 * Anyone can request any path, and the counter runs without consent, so a path is kept only
 * when it cannot plausibly carry personal data or a secret. A path that could (an email
 * address, a number or date with six or more digits, a token-like word, an IP address, or
 * any character a plain path does not need) counts under {@see ActivitySource::OTHER}, so the day's total stays true
 * while the address itself is never stored.
 */
final class ActivityNotFoundSubject
{
    /**
     * The most distinct paths one site and language may gather in a five-minute bucket. Real
     * broken links stay well inside it; it stops a flood of invented paths from adding rows
     * without end. Paths beyond it count under {@see ActivitySource::OTHER}.
     */
    public const int MAX_PATHS_PER_BUCKET = 100;

    /** The longest path kept. Longer ones are rarely real links and count as other. */
    public const int MAX_PATH_LENGTH = 120;

    private const string PATH_PATTERN = '~\A/[A-Za-z0-9\-._\~/]{0,119}\z~';

    /** Six or more digits in total. */
    private const int MAX_DIGITS_IN_NUMBER = 5;

    /**
     * Digits, alone or joined by `-` or `.`: a phone number (`07700-900-123`), an order number
     * or a date (`1990-01-01`). One with six or more digits in total is not kept.
     */
    private const string NUMBER_PATTERN = '~\d(?:[-.]?\d)*~';

    /**
     * A word (between `/`, `-`, `_` and `.`) of 12 or more letters and digits with three or more
     * capitals, or of 32 or more, has the shape of a generated token (`CqUafhJmZaHkWpVrXeNtLyBs`)
     * rather than a slug.
     */
    private const string MIXED_CASE_TOKEN_PATTERN = '~(?:\A|[/\-_.])(?=(?:[a-z0-9]*[A-Z]){3})[A-Za-z0-9]{12,}(?=[/\-_.]|\z)~';

    private const string LONG_WORD_PATTERN = '~[A-Za-z0-9]{32,}~';

    /** A segment of 20 or more characters with a digit in it has the shape of a token or ID. */
    private const string TOKEN_SEGMENT_PATTERN = '~(?:\A|/)(?=[^/]*\d)[^/]{20,}(?:/|\z)~';

    private const string EMBEDDED_IPV4_PATTERN = '~(?<!\d)\d{1,3}(?:[.-]\d{1,3}){3}(?!\d)~';

    /** The key to count a requested path under: the path itself, or other when it is unsafe to keep. */
    public static function storableKey(string $path): string
    {
        $path = rawurldecode(explode('?', $path, 2)[0]);
        $path = $path === '/' ? '/' : (rtrim($path, '/') ?: '/');

        if (mb_strlen($path) > self::MAX_PATH_LENGTH
            || preg_match(self::PATH_PATTERN, $path) !== 1
            || self::hasLongNumber($path)
            || preg_match(self::MIXED_CASE_TOKEN_PATTERN, $path) === 1
            || preg_match(self::LONG_WORD_PATTERN, $path) === 1
            || preg_match(self::TOKEN_SEGMENT_PATTERN, $path) === 1
            || preg_match(self::EMBEDDED_IPV4_PATTERN, $path) === 1
        ) {
            return ActivitySource::OTHER;
        }

        return $path;
    }

    private static function hasLongNumber(string $path): bool
    {
        preg_match_all(self::NUMBER_PATTERN, $path, $matches);

        return array_any($matches[0], fn (string $number): bool => strlen((string) preg_replace('~\D~', '', $number)) > self::MAX_DIGITS_IN_NUMBER);
    }
}
