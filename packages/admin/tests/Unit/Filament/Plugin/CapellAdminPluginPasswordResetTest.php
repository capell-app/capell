<?php

declare(strict_types=1);

use Capell\Admin\Filament\Plugin\CapellAdminPlugin;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Panel;

it('offers a forgotten password link on a sign-in panel made by filament:install', function (): void {
    $panel = Panel::make()->id('installed')->login();

    CapellAdminPlugin::make()->register($panel);

    expect($panel->hasPasswordReset())->toBeTrue()
        ->and($panel->getRequestPasswordResetRouteAction())->toBe(RequestPasswordReset::class);
});

it('keeps a password reset page the panel already chose', function (): void {
    $panel = Panel::make()->id('custom-reset')->login()->passwordReset(requestAction: 'App\\Auth\\RequestReset');

    CapellAdminPlugin::make()->register($panel);

    expect($panel->getRequestPasswordResetRouteAction())->toBe('App\\Auth\\RequestReset');
});

it('adds no password reset to a panel without a sign-in page', function (): void {
    $panel = Panel::make()->id('no-login');

    CapellAdminPlugin::make()->register($panel);

    expect($panel->hasPasswordReset())->toBeFalse();
});
