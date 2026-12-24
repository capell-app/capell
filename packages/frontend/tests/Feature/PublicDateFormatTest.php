<?php

declare(strict_types=1);

use Capell\Frontend\Actions\FillPublicDateFormatAction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;

function publicCard(string $component): string
{
    return Blade::render(
        '<x-dynamic-component :$component title="Lemon drizzle cake" :publish-date="$date" publish-date-position="top" />',
        ['component' => 'capell::asset.' . $component, 'date' => CarbonImmutable::parse('2027-05-13 09:00')],
    );
}

it('writes public dates in the format of the whole installation', function (): void {
    expect(config('capell-frontend.date_format'))->toBe('j M Y');

    config()->set('capell.date_formats.date', 'd.m.Y');
    config()->set('capell-frontend.date_format');
    (new FillPublicDateFormatAction)();

    expect(config('capell-frontend.date_format'))->toBe('d.m.Y')
        ->and(publicCard('tile'))->toContain('13.05.2027')
        ->and(publicCard('index'))->toContain('13.05.2027');
});

it('writes the month on a public card in the language of the page', function (string $component): void {
    app()->setLocale('de');

    expect(publicCard($component))->toContain('13 Mai 2027')->not->toContain('May');
})->with(['tile', 'index']);

it('keeps the format an application chose for its public pages', function (): void {
    config()->set('capell-frontend.date_format', 'M jS, Y');
    (new FillPublicDateFormatAction)();

    expect(config('capell-frontend.date_format'))->toBe('M jS, Y')
        ->and(publicCard('tile'))->toContain('May 13th, 2027');
});
