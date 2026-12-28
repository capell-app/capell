<?php

declare(strict_types=1);

use Capell\Core\Exceptions\NonInteractiveInputRequiredException;

it('lists every valid value so a script can retry without guessing', function (): void {
    $exception = new NonInteractiveInputRequiredException('Maker', 'Pass a maker argument.', ['core.action', 'core.data']);

    expect($exception->getMessage())->toContain('Maker', 'Pass a maker argument.', 'core.action', 'core.data')
        ->and($exception->validValues)->toBe(['core.action', 'core.data']);
});

it('keeps the valid values when another missing input is added', function (): void {
    $combined = new NonInteractiveInputRequiredException('Maker', 'Pass a maker argument.', ['core.action'])
        ->withAlsoRequired('Pass --name=<name>.');

    expect($combined->getMessage())->toContain('Maker', 'Pass a maker argument.', 'Pass --name=<name>.', 'core.action');
});

it('keeps the plain message when there is nothing to list', function (): void {
    expect(new NonInteractiveInputRequiredException('Site URL', 'Pass --url=<url>.')->getMessage())
        ->toContain('Site URL', 'Pass --url=<url>.')
        ->not->toContain('Valid values');
});
