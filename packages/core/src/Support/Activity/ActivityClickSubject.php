<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

/**
 * The bucket subject for a counted click: the page it happened on and the click's name.
 *
 * A name says where a click went or which control it was, never what the control said:
 * visible text can hold personal data, so link text and labels are never sent or stored.
 * A name is one of:
 * - the path of one of the site's own pages (`/pricing`); any other same-site link is `link`;
 * - an outside link's host (`external:example.com`);
 * - a site's own label from `data-capell-track` (`track:hero-signup`);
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

    private const string NAME_PATTERN = '~\A(?:'
        . '/[A-Za-z0-9\-._\~%!$&\'()*+,;=:@/]{0,119}'
        . '|external:[a-z0-9](?:[a-z0-9.-]{0,98}[a-z0-9])?'
        . '|track:[A-Za-z0-9][A-Za-z0-9 ._:/-]{0,79}'
        . '|button|link|mailto|tel'
        . ')\z~';

    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    public static function key(int|string $pageUrlId, string $name): string
    {
        return $pageUrlId . ' ' . $name;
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
