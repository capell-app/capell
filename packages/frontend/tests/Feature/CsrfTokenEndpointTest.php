<?php

declare(strict_types=1);

use Illuminate\Routing\Route as IlluminateRoute;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\getJson;

it('hands each visitor their own session token and never lets it be cached', function (): void {
    $response = getJson(route('capell-frontend.csrf-token', absolute: false))->assertOk();

    expect($response->json('token'))->toBeString()->not->toBe('')
        ->and($response->json('token'))->toBe(session()->token())
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('serves the endpoint from the reserved capell path, outside the page routes', function (): void {
    $route = Route::getRoutes()->getByName('capell-frontend.csrf-token');

    throw_unless($route instanceof IlluminateRoute, RuntimeException::class, 'Expected the CSRF token route to be registered.');

    expect(route('capell-frontend.csrf-token', absolute: false))->toBe('/_capell/csrf-token')
        ->and($route->gatherMiddleware())->toContain('web')->not->toContain('capell-frontend');
});
