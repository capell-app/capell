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
 * - a referrer is another site's hostname, as {@see ActivityHostName} stores it; the path,
 *   query and anything else in the referring address are never sent;
 * - a campaign is `source|medium|campaign` from the landing address's `utm_source`,
 *   `utm_medium` and `utm_campaign`. Each value is lowercased and must be at most 60
 *   characters of letters, digits, spaces, dots, underscores, plus signs and hyphens. A value
 *   that could identify a person (an email address, a web address, or five digits in a row
 *   or ten in all, as in an account, order or phone number) is dropped. A campaign without a
 *   usable source is not recorded.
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

    /** A referring host, or null when it is not a valid hostname. */
    public static function referrerKey(mixed $host): ?string
    {
        return ActivityHostName::normalise($host);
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
