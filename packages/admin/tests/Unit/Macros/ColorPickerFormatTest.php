<?php

declare(strict_types=1);

use Capell\Admin\Tests\Fixtures\Livewire;
use Filament\Forms\Components\ColorPicker;
use Filament\Schemas\Schema;

it('opens a form whatever colour is stored', function (string $stored, string $format): void {
    $picker = Schema::make(Livewire::make()->data(['colour' => $stored]))
        ->statePath('data')
        ->components([ColorPicker::make('colour')->autoFormat()])
        ->getComponents()[0];
    assert($picker instanceof ColorPicker);

    expect($picker->getFormat())->toBe($format);
})->with([
    'hex' => ['#336699', 'hex'],
    'rgb' => ['rgb(51, 102, 153)', 'rgba'],
    'hex with transparency' => ['#33669980', 'hex'],
    'hsl' => ['hsl(210, 50%, 40%)', 'hsl'],
    'a colour name' => ['light', 'hex'],
]);
