<?php

declare(strict_types=1);

use Filament\Forms\Components\ColorPicker;

it('opens a form whatever colour is stored', function (string $stored, string $format): void {
    $picker = ColorPicker::make('colour')->autoFormat();

    expect((fn (): mixed => $picker->evaluate($this->format, ['state' => $stored]))->call($picker))->toBe($format);
})->with([
    'hex' => ['#336699', 'hex'],
    'rgb' => ['rgb(51, 102, 153)', 'rgba'],
    'hex with transparency' => ['#33669980', 'hex'],
    'hsl' => ['hsl(210, 50%, 40%)', 'hsl'],
    'a colour name' => ['light', 'hex'],
]);
