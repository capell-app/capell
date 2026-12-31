<?php

declare(strict_types=1);

use Capell\Admin\Support\Filament\FilamentPanels;
use Illuminate\Auth\SessionGuard;
use Spatie\Permission\Models\Role;

it('leads somebody who is signed out to the sign-in of the panel', function (string $method, string $route, array $parameters): void {
    $this->call($method, route($route, $parameters))
        ->assertRedirect(FilamentPanels::get('admin')->getLoginUrl());
})->with([
    'page tree' => ['GET', 'capell-admin.api.page-tree', []],
    'resource overlay' => ['GET', 'capell-admin.api.frontend-resource-debug-overlay', []],
    'resource overlay script' => ['GET', 'capell-admin.api.frontend-resource-debug-overlay-script', []],
    'keeping a page to oneself' => ['POST', 'capell-admin.api.pages.content-lock.heartbeat', ['page' => 1]],
    'letting a page go' => ['POST', 'capell-admin.api.pages.content-lock.release', ['page' => 1]],
    'own language' => ['POST', 'capell-admin.profile.language.update', []],
    'avatar' => ['GET', 'capell-admin.avatar', ['initials' => 'AS']],
]);

it('serves somebody who is signed in to a panel with a guard of its own', function (): void {
    config()->set('auth.guards.admin', config('auth.guards.web'));
    $panel = FilamentPanels::get('admin');
    $panel->authGuard('admin');

    $guard = $panel->auth();
    assert($guard instanceof SessionGuard);
    Role::findOrCreate('panel_user', 'web');
    $user = $this->createUserWithRole('panel_user');
    // Shield 4.4 asks for the sign-in role under the guard of the panel, 4.3 under any.
    $user->assignRole(Role::findOrCreate('panel_user', 'admin'));

    auth()->shouldUse('web');

    $this->withSession([$guard->getName() => $user->getAuthIdentifier()])
        ->get(route('capell-admin.avatar', ['initials' => 'AS']))
        ->assertOk();
});
