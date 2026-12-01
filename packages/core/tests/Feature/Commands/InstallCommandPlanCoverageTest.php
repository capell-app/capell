<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Input\InputOption;

it('prints a non-interactive fresh demo install plan without mutating the application', function (): void {
    artisanCommand('capell:install', [
        '--plan' => true,
        '--fresh' => 'force',
        '--demo' => true,
        '--package-mode' => 'core',
        '--url' => 'https://example.test',
        '--name' => 'Capell Admin',
        '--email' => 'admin@example.test',
        '--password' => 'password',
        '--no-boost-install' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('You are about to install Capell with a forced fresh database refresh, demo content and a plan-only preview.')
        ->expectsOutputToContain('Capell Install Plan')
        ->expectsOutputToContain('Run preflight checks')
        ->expectsOutputToContain('Mark Capell core installed')
        ->assertSuccessful();
});

it('can explicitly skip all install side effects', function (): void {
    artisanCommand('capell:install', [
        '--no-side-effects' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('Skipping all side effects (--no-side-effects).')
        ->assertSuccessful();
});

it('describes every capell:install option in its help so none is a bare flag', function (): void {
    $undescribed = collect(Artisan::all()['capell:install']->getDefinition()->getOptions())
        ->filter(fn (InputOption $option): bool => trim($option->getDescription()) === '')
        ->keys()
        ->all();

    expect($undescribed)->toBe([]);
});

it('warns in the --demo help that it sets up several sites and languages unless they are overridden', function (): void {
    $description = Artisan::all()['capell:install']->getDefinition()->getOption('demo')->getDescription();

    expect($description)->toContain('three sites')->toContain('--sites')->toContain('--languages');
});
