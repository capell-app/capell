<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Input\InputOption;

it('prints a non-interactive fresh demo install plan without mutating the application', function (): void {
    artisanCommand('capell:install', [
        '--plan' => true,
        '--force' => true,
        '--demo' => true,
        '--url' => 'https://example.test',
        '--admin-email' => 'admin@example.test',
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('You are about to install Capell with a forced fresh database refresh, demo content and a plan-only preview.')
        ->expectsOutputToContain('Capell Install Plan')
        ->expectsOutputToContain('Run preflight checks')
        ->expectsOutputToContain('Mark Capell core installed')
        ->assertSuccessful();
});

it('describes every capell:install option in its help so none is a bare flag', function (): void {
    $undescribed = collect(Artisan::all()['capell:install']->getDefinition()->getOptions())
        ->filter(fn (InputOption $option): bool => trim($option->getDescription()) === '')
        ->keys()
        ->all();

    expect($undescribed)->toBe([]);
});

it('says in the --demo help that the demo is one site in the application language', function (): void {
    $description = Artisan::all()['capell:install']->getDefinition()->getOption('demo')->getDescription();

    expect($description)->toContain('one site')->toContain('application language')
        ->not->toContain('--sites')->not->toContain('--languages');
});
