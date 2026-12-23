<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Publishing;

use Capell\Admin\Actions\Dashboard\ResolveDashboardSiteTimezoneAction;
use Capell\Core\Models\Site;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Database\Eloquent\Model;

/**
 * The time zone a record is scheduled in, and dates written so nobody has to guess it.
 *
 * Dates are stored in the application's own zone. People choose and read them in their site's zone,
 * the one the dashboard's publishing deadlines use.
 */
final class ScheduleTime
{
    public static function zoneFor(?Model $record): string
    {
        $site = $record instanceof Site ? $record : null;

        if (! $site instanceof Site && $record instanceof Model && $record->isRelation('site')) {
            $site = $record->getRelationValue('site');
        }

        return self::zoneForSite($site instanceof Site ? $site : null);
    }

    public static function zoneForSite(?Site $site): string
    {
        return $site instanceof Site
            ? resolve(ResolveDashboardSiteTimezoneAction::class)->handle($site)
            : FilamentTimezone::get();
    }

    /** "12 Jun 2027, 09:00 (Europe/London, UTC+01:00)" */
    public static function format(CarbonInterface $at, string $zone, string $dateFormat = 'j M Y, H:i'): string
    {
        $local = CarbonImmutable::instance($at)->setTimezone($zone);

        return sprintf('%s (%s)', $local->translatedFormat($dateFormat), self::describeZone($local, $zone));
    }

    /** "Europe/London, UTC+01:00": the offset is the one on that date, which changes with the clocks. UTC is its own offset. */
    public static function describeZone(CarbonInterface $at, string $zone): string
    {
        return $zone === 'UTC' ? $zone : $zone . ', UTC' . CarbonImmutable::instance($at)->setTimezone($zone)->format('P');
    }

    /**
     * The moment a date and time stands for in a zone. PHP's own choice for a time that comes round twice
     * differs from zone to zone, so it is made here: always the first one. A time the clocks skip moves
     * forward by as much as the clocks do.
     */
    public static function momentOf(string $typed, string $zone): CarbonImmutable
    {
        $wallClock = CarbonImmutable::parse($typed)->shiftTimezone('UTC')->getTimestamp();
        $offsets = self::offsetsAround($wallClock, $zone);
        $moments = array_filter(
            array_map(static fn (int $offset): int => $wallClock - $offset, $offsets),
            static fn (int $moment): bool => $moment + self::offsetAt($moment, $zone) === $wallClock,
        );

        return CarbonImmutable::createFromTimestamp($moments === [] ? $wallClock - $offsets[0] : min($moments), $zone);
    }

    /** "This happens on Saturday 12 June 2027, 09:00 (Europe/London, UTC+01:00)." */
    public static function confirm(CarbonInterface $at, string $zone): string
    {
        return (string) __('capell-admin::publish_panel.schedule_goes_ahead', ['date' => self::format($at, $zone, 'l j F Y, H:i')]);
    }

    /** The date and time as typed, what it stands for, and why the two differ when the clocks change. */
    public static function explain(string $typed, string $zone): string
    {
        $moment = self::momentOf($typed, $zone);
        $typedTime = CarbonImmutable::parse($typed)->format('H:i');
        $sentences = [self::confirm($moment, $zone)];

        if ($typedTime !== $moment->format('H:i')) {
            $sentences[] = __('capell-admin::publish_panel.schedule_time_skipped', ['time' => $typedTime, 'actual' => $moment->format('H:i')]);
        } elseif (self::comesRoundAgain($moment, $zone)) {
            $sentences[] = __('capell-admin::publish_panel.schedule_time_repeated', ['time' => $typedTime]);
        }

        return implode(' ', $sentences);
    }

    private static function comesRoundAgain(CarbonImmutable $moment, string $zone): bool
    {
        $wallClock = $moment->getTimestamp() + $moment->getOffset();

        foreach (self::offsetsAround($wallClock, $zone) as $offset) {
            $other = $wallClock - $offset;

            if ($other !== $moment->getTimestamp() && $other + self::offsetAt($other, $zone) === $wallClock) {
                return true;
            }
        }

        return false;
    }

    /** @return non-empty-list<int> The zone's offsets in the day either side, in the order they apply. */
    private static function offsetsAround(int $wallClock, string $zone): array
    {
        return array_values(array_unique([
            self::offsetAt($wallClock - 86400, $zone),
            self::offsetAt($wallClock + 86400, $zone),
        ]));
    }

    private static function offsetAt(int $timestamp, string $zone): int
    {
        return CarbonImmutable::createFromTimestamp($timestamp, $zone)->getOffset();
    }
}
