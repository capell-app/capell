<?php

declare(strict_types=1);

namespace Capell\Core\Support\Url;

use Normalizer;

/**
 * Compares a requested path with a stored page address the same way on every
 * database.
 *
 * Databases disagree about when two addresses are equal: MySQL ignores case,
 * accents and trailing spaces, SQLite and PostgreSQL do not. A lookup may
 * return more rows than asked for or fewer, so the decision is made here.
 */
final class PageUrlSpelling
{
    /** The path with one slash between segments and none at the end; case and encoding stay as written. */
    public static function singleSlashes(string $path): string
    {
        return '/' . implode('/', self::segments($path));
    }

    /** @return list<string> the path's segments as written, without empty ones */
    public static function segments(string $path): array
    {
        return array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
    }

    /** Whether the requested path is the stored address letter for letter, or the encoded form a browser sends for it. */
    public static function isOwn(string $stored, string $requested): bool
    {
        return $stored === $requested || self::encoded($stored) === $requested;
    }

    /**
     * Every form an address may be stored in when the requested path is its
     * own. Imported and hand-written addresses are not always encoded the way
     * a browser sends them.
     *
     * @return non-empty-list<string>
     */
    public static function ownValues(string $requested): array
    {
        if (! str_contains($requested, '%')) {
            return [$requested];
        }

        $forms = [(string) preg_replace_callback('/%[0-9A-F]{2}/', static fn (array $digits): string => strtolower($digits[0]), $requested)];
        $decoded = rawurldecode($requested);

        if (mb_check_encoding($decoded, 'UTF-8') && preg_match('/[\x00-\x1F\x7F]/', $decoded) !== 1) {
            $forms[] = $decoded;
        }

        return array_values(array_unique([$requested, ...array_filter($forms, static fn (string $form): bool => self::isOwn($form, $requested))]));
    }

    /**
     * Whether the requested path means the stored address in another spelling:
     * other letter case, other percent-encoding, extra slashes, spaces at the
     * end, or accents typed for a plain address.
     */
    public static function matches(string $stored, string $requested): bool
    {
        $key = self::key($stored);

        return $key !== null && in_array($key, [self::key($requested), self::plainKey($requested)], true);
    }

    /** The stored address as it is sent in a link or a redirect. */
    public static function encoded(string $stored): string
    {
        return UrlPathNormalizer::canonicalEncoding($stored);
    }

    /** An encoded path without spaces at its end; a path of spaces only stays as it is. */
    public static function withoutEndSpaces(string $encoded): string
    {
        $trimmed = (string) preg_replace('/(?:%20)+$/', '', $encoded);

        return $trimmed === '' || str_ends_with($trimmed, '/') ? $encoded : $trimmed;
    }

    /**
     * Every value LOWER(url) can have for an address that matches the
     * requested path. Some databases lower only the letters a to z, so
     * accented capitals are listed too. Empty when the path is not valid text.
     *
     * @return list<string>
     */
    public static function lookupValues(string $requested): array
    {
        $key = self::key($requested);

        if ($key === null) {
            return [];
        }

        $values = [];

        foreach ([$key, mb_strtoupper($key), mb_convert_case($key, MB_CASE_TITLE), self::plainKey($requested) ?? $key] as $value) {
            // Bytes, not characters: strtolower() lowers a to z only, as those databases do.
            $values[] = strtolower($value);
            $values[] = strtolower(self::encoded($value));
        }

        return array_values(array_unique($values));
    }

    private static function key(string $path): ?string
    {
        $decoded = rawurldecode($path);

        if (! mb_check_encoding($decoded, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1) {
            return null;
        }

        return mb_strtolower(self::singleSlashes(rtrim($decoded, '/ ')));
    }

    /** Without the accents on Latin letters. Letters of other scripts stay: without its marks a word there is another word. */
    private static function plainKey(string $path): ?string
    {
        $key = self::key($path);

        if ($key === null) {
            return null;
        }

        $plain = preg_replace('/(\p{Latin})\p{Mn}+/u', '$1', (string) Normalizer::normalize($key, Normalizer::FORM_D));

        return Normalizer::normalize((string) $plain, Normalizer::FORM_C) ?: $key;
    }
}
