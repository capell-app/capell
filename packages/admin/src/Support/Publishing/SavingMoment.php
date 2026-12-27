<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Publishing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** A moment as somebody would say it: "today 14:10", "yesterday 09:00", "3 January, 09:00". */
final class SavingMoment
{
    public static function say(CarbonInterface $at, string $zone): string
    {
        $local = CarbonImmutable::instance($at)->setTimezone($zone)->settings(['locale' => app()->getLocale()]);
        $now = CarbonImmutable::now($zone);
        $time = $local->format('H:i');

        return match (true) {
            $local->isSameDay($now) => (string) __('capell-admin::page_saving.today_at', ['time' => $time]),
            $local->isSameDay($now->subDay()) => (string) __('capell-admin::page_saving.yesterday_at', ['time' => $time]),
            default => (string) __('capell-admin::page_saving.date_at', [
                'date' => $local->translatedFormat((string) ($local->year === $now->year ? __('capell-admin::page_saving.date_format') : __('capell-admin::page_saving.date_format_year'))),
                'time' => $time,
            ]),
        };
    }
}
