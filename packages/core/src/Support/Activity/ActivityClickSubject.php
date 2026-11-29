<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

/**
 * The bucket subject for a counted click: the page it happened on and the click's name.
 *
 * A name says where a click went or which control it was, never what the control said:
 * visible text can hold personal data, so link text and labels are never sent or stored.
 * The counter runs without consent, so the server keeps only names a genuine beacon sends:
 * - the path of one of the site's own pages (`/pricing`); any other same-site link is `link`;
 * - an outside link's hostname (`external:example.com`): lowercase letters, digits, hyphens
 *   and dots, each label at most 63 characters and the whole host at most 253;
 * - a `data-capell-track` slug from theme or template markup (`track:hero-signup`), in the
 *   format of {@see self::TRACK_LABEL_PATTERN};
 * - `button`, `link`, `mailto` or `tel`, which keep no address or number.
 */
final class ActivityClickSubject
{
    /** The most clicks one beacon request may carry. */
    public const int MAX_NAMES = 20;

    /**
     * The most distinct click names one page may gather in a five-minute bucket. A page's real
     * controls stay well inside it; it stops a forged beacon from inventing names without end.
     */
    public const int MAX_NAMES_PER_PAGE_BUCKET = 100;

    /** The longest key the `activity_buckets.subject_key` column holds. */
    public const int MAX_KEY_LENGTH = 191;

    /**
     * A `data-capell-track` label: lowercase letters, digits and hyphens with at least one
     * letter, starting and ending with a letter or digit, at most 64 characters. A label with
     * no letter has the shape of a record ID. The beacon and the public HTML safety check
     * apply the same rule.
     */
    public const string TRACK_LABEL_PATTERN = '(?=[a-z0-9-]*[a-z])[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?';

    private const string HOST_LABEL = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    private const string NAME_PATTERN = '~\A(?:'
        . '/[A-Za-z0-9\-._\~%!$&\'()*+,;=:@/]{0,119}'
        . '|external:(?=[a-z0-9.-]{1,253}\z)' . self::HOST_LABEL . '(?:\.' . self::HOST_LABEL . ')*'
        . '|track:' . self::TRACK_LABEL_PATTERN
        . '|button|link|mailto|tel'
        . ')\z~';

    public static function isValidTrackLabel(string $label): bool
    {
        return preg_match('~\A' . self::TRACK_LABEL_PATTERN . '\z~', $label) === 1;
    }

    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /**
     * The name as it is stored, or null when a genuine beacon could never have sent it. Only
     * a host is lowercased, as a browser reports it; a `track:` slug must already be lowercase.
     */
    public static function normalise(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        if (str_starts_with($name, 'external:')) {
            $name = 'external:' . strtolower(substr($name, strlen('external:')));
        }

        return self::isValidName($name) ? $name : null;
    }

    public static function key(int|string $pageUrlId, string $name): string
    {
        return $pageUrlId . ' ' . $name;
    }

    /**
     * The key to store a click under. A real host too long for the column counts as `link`
     * rather than failing the rest of its batch.
     */
    public static function storableKey(int|string $pageUrlId, string $name): string
    {
        $key = self::key($pageUrlId, $name);

        return strlen($key) <= self::MAX_KEY_LENGTH ? $key : self::key($pageUrlId, 'link');
    }

    /** @return array{pageUrlId: int, name: string}|null */
    public static function parse(string $key): ?array
    {
        if (preg_match('~\A([1-9]\d*) (.+)\z~', $key, $matches) !== 1 || ! self::isValidName($matches[2])) {
            return null;
        }

        return ['pageUrlId' => (int) $matches[1], 'name' => $matches[2]];
    }
}
