<?php

declare(strict_types=1);

use Capell\Core\Support\Dates\DisplayDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;

it('writes a date, and a date with its time, in one format', function (): void {
    $at = CarbonImmutable::parse('2027-07-13 19:30:15', 'UTC');

    expect(DisplayDate::date($at))->toBe('13 Jul 2027')
        ->and(DisplayDate::dateTime($at))->toBe('13 Jul 2027, 19:30')
        ->and(DisplayDate::dateTime($at, weekday: true))->toBe('Tuesday 13 Jul 2027, 19:30')
        ->and(DisplayDate::date(Date::parse('2027-07-13')))->toBe('13 Jul 2027')
        ->and(DisplayDate::date(null))->toBe('')
        ->and(DisplayDate::dateTime(null))->toBe('');
});

it('follows the configured formats', function (): void {
    config()->set('capell.date_formats', ['date' => 'M j, Y', 'date_time' => 'M j, Y, g:i A']);
    $at = CarbonImmutable::parse('2027-07-13 19:30', 'UTC');

    expect(DisplayDate::date($at))->toBe('Jul 13, 2027')
        ->and(DisplayDate::dateTime($at))->toBe('Jul 13, 2027, 7:30 PM');
});

it('uses the standard format when one is missing or empty', function (mixed $formats): void {
    config()->set('capell.date_formats', $formats);

    expect(DisplayDate::dateFormat())->toBe('j M Y')
        ->and(DisplayDate::dateTimeFormat())->toBe('j M Y, H:i');
})->with([
    'nothing' => [null],
    'an older file without it' => [[]],
    'empty text' => [['date' => '', 'date_time' => ' ']],
]);

it('writes in the language of the reader and in the zone asked for', function (): void {
    $at = CarbonImmutable::parse('2027-04-30 23:30', 'UTC');
    app()->setLocale('de');

    expect(DisplayDate::dateTime($at, 'Europe/Berlin', weekday: true))->toBe('Samstag 1 Mai 2027, 01:30')
        ->and($at->format('Y-m-d H:i e'))->toBe('2027-04-30 23:30 UTC');
});
