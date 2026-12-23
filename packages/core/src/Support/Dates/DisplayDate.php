<?php

declare(strict_types=1);

namespace Capell\Core\Support\Dates;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Writes a date for people to read, in the format of `capell.date_formats` and in the reader's language.
 *
 * Use it wherever a date is shown: a screen, a public page, an email, a report. Dates that are stored,
 * compared or sent to another program keep a format of their own.
 */
final class DisplayDate
{
    private const string DATE = 'j M Y';

    private const string DATE_TIME = 'j M Y, H:i';

    /** "13 Jul 2027", or "Tuesday 13 Jul 2027" with the weekday. Nothing for no date. */
    public static function date(?DateTimeInterface $at, ?string $zone = null, bool $weekday = false): string
    {
        return self::write($at, ($weekday ? 'l ' : '') . self::dateFormat(), $zone);
    }

    /** "13 Jul 2027, 19:30", or "Tuesday 13 Jul 2027, 19:30" with the weekday. Nothing for no date. */
    public static function dateTime(?DateTimeInterface $at, ?string $zone = null, bool $weekday = false): string
    {
        return self::write($at, ($weekday ? 'l ' : '') . self::dateTimeFormat(), $zone);
    }

    /** For a place with a format of its own, such as a setting of an application. */
    public static function write(?DateTimeInterface $at, string $format, ?string $zone = null): string
    {
        if (! $at instanceof DateTimeInterface) {
            return '';
        }

        $local = CarbonImmutable::instance($at)->settings(['locale' => app()->getLocale()]);

        return ($zone === null ? $local : $local->setTimezone($zone))->translatedFormat($format);
    }

    /** The format itself, for a component that writes the date, such as a table column. */
    public static function dateFormat(): string
    {
        return self::configured('date', self::DATE);
    }

    public static function dateTimeFormat(): string
    {
        return self::configured('date_time', self::DATE_TIME);
    }

    /** An empty or missing format would leave every date blank, so the standard one is used. */
    private static function configured(string $key, string $standard): string
    {
        $format = config('capell.date_formats.' . $key);

        return is_string($format) && trim($format) !== '' ? $format : $standard;
    }
}
