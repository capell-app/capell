<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Capell\Core\Actions\Activity\RecordSearchActivityAction;

/**
 * The names under which the activity counter records where a visit arrived from, as daily
 * totals with no visitor link.
 *
 * The counter can run without consent, so a source keeps only what names a site or a
 * campaign, never a visitor:
 * - a referrer is another public site's hostname, as {@see ActivityHostName} stores it; the
 *   path, query and anything else in the referring address are never sent. See
 *   {@see self::referrerKey()} for the names that are dropped because they name a machine or
 *   a private network rather than a site. This is the authority: the beacon pre-filters only
 *   the simplest of them;
 * - a campaign is `source|medium|campaign` from the landing address's `utm_source`,
 *   `utm_medium` and `utm_campaign`. Each value is lowercased and must be at most 60
 *   characters of letters, digits, spaces, dots, underscores, plus signs and hyphens, so an
 *   email address (`@`) or a full web address (`:` and `/`) cannot pass. A value with five
 *   digits in a row or ten in all, as in an account, order or phone number, is dropped. A
 *   campaign without a usable source is not recorded. These rules check characters and
 *   digits only: a name or a bare domain made of allowed characters is kept, so a site owner
 *   must not put personal data in utm values.
 */
final class ActivitySource
{
    /**
     * The most distinct source names one site may gather per language, type and day. Past it,
     * new names count under {@see self::OTHER}, so totals stay true while a forged beacon
     * cannot add rows without end.
     */
    public const int MAX_NAMES_PER_DAY = 200;

    /** The name new sources count under once a day's limit is reached. No valid name matches it. */
    public const string OTHER = '(other)';

    private const int MAX_CAMPAIGN_VALUE_LENGTH = 60;

    private const string CAMPAIGN_VALUE_PATTERN = '~\A[a-z0-9](?:[a-z0-9 ._+-]*[a-z0-9])?\z~';

    private const string CAMPAIGN_SEPARATOR = '|';

    /**
     * Four groups of one to three digits joined by dots or hyphens: an IPv4 address, alone or
     * carried inside a wildcard-DNS name such as `10.0.0.5.nip.io` or `192-168-1-20.sslip.io`.
     */
    private const string EMBEDDED_IPV4_PATTERN = '~(?<!\d)\d{1,3}(?:[.-]\d{1,3}){3}(?!\d)~';

    /** The generated list of top-level domains delegated in the DNS root zone. */
    private const string ROOT_ZONE_TLDS = __DIR__ . '/../../../resources/data/root-zone-tlds.php';

    /** @var array<string, int>|null */
    private static ?array $rootZoneTlds = null;

    /**
     * A referring host, or null when it does not name a public site. A trailing dot (a fully
     * qualified name) is removed. The host is dropped when it:
     * - is not a valid hostname, or has no dot;
     * - is under a top-level domain that is not delegated in the DNS root zone, so it names a
     *   private network (`.local`, `.lan`, `.home`, `.corp`, `.internal`, `.localdomain`) or
     *   an IP address;
     * - is under `.arpa`, the infrastructure domain that holds `home.arpa`;
     * - carries an IPv4 address, as wildcard-DNS services such as nip.io and sslip.io do.
     *
     * A private name under a delegated top-level domain, such as a router's `fritz.box`,
     * cannot be told apart from a public site by its name, so it is kept.
     */
    public static function referrerKey(mixed $host): ?string
    {
        if (is_string($host) && str_ends_with($host, '.')) {
            $host = substr($host, 0, -1);
        }

        $host = ActivityHostName::normalise($host);

        if ($host === null || ! str_contains($host, '.')) {
            return null;
        }

        $tld = substr($host, (int) strrpos($host, '.') + 1);

        if ($tld === 'arpa' || ! isset(self::rootZoneTlds()[$tld])) {
            return null;
        }

        if (preg_match(self::EMBEDDED_IPV4_PATTERN, $host) === 1) {
            return null;
        }

        return $host;
    }

    /** The campaign's stored name, or null when it has no usable `utm_source`. */
    public static function campaignKey(mixed $source, mixed $medium, mixed $campaign): ?string
    {
        $source = self::campaignValue($source);

        if ($source === null) {
            return null;
        }

        return implode(self::CAMPAIGN_SEPARATOR, [
            $source,
            self::campaignValue($medium) ?? '',
            self::campaignValue($campaign) ?? '',
        ]);
    }

    /**
     * The parts of a stored campaign name.
     *
     * @return array{source: string, medium: string, campaign: string}
     */
    public static function campaignParts(string $key): array
    {
        $parts = explode(self::CAMPAIGN_SEPARATOR, $key, 3) + ['', '', ''];

        return ['source' => $parts[0], 'medium' => $parts[1], 'campaign' => $parts[2]];
    }

    /** @return array<string, int> */
    private static function rootZoneTlds(): array
    {
        if (self::$rootZoneTlds === null) {
            /** @var list<string> $tlds */
            $tlds = require self::ROOT_ZONE_TLDS;
            self::$rootZoneTlds = array_flip($tlds);
        }

        return self::$rootZoneTlds;
    }

    private static function campaignValue(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = RecordSearchActivityAction::normalize($value);

        if ($value === null
            || strlen($value) > self::MAX_CAMPAIGN_VALUE_LENGTH
            || preg_match(self::CAMPAIGN_VALUE_PATTERN, $value) !== 1
            || preg_match('~\d{5}~', $value) === 1
            || preg_match_all('~\d~', $value) >= 10
        ) {
            return null;
        }

        return $value;
    }
}
