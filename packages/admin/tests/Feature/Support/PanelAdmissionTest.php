<?php

declare(strict_types=1);

use Capell\Admin\Support\PanelAdmission;
use Capell\Admin\Tests\Fixtures\Models\DiagnosticsHostUser;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;

it('lets a person open the panel by the rule Filament signs them in with', function (string $environment, object $person, bool $admitted): void {
    config(['app.env' => $environment]);

    expect(PanelAdmission::admits($person, Panel::make()->id('backoffice')))->toBe($admitted);
})->with([
    'a stock User model on a local machine' => ['local', fn (): object => new DiagnosticsHostUser, true],
    'a stock User model on a server' => ['production', fn (): object => new DiagnosticsHostUser, false],
    'a model that lets them in' => ['production', fn (): object => personWhoMayOpenThePanel(true), true],
    'a model that turns them away on a local machine' => ['local', fn (): object => personWhoMayOpenThePanel(false), false],
]);

it('admits nobody when nobody is signed in', function (): void {
    config(['app.env' => 'local']);

    expect(PanelAdmission::admits(null, Panel::make()->id('backoffice')))->toBeFalse();
});

function personWhoMayOpenThePanel(bool $may): FilamentUser
{
    $person = Mockery::mock(FilamentUser::class);
    $person->allows('canAccessPanel')->andReturn($may);

    return $person;
}
