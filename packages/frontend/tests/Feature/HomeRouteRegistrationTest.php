<?php

declare(strict_types=1);

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;

it('keeps the packaged frontend home route disabled by default', function (): void {
    $originalRouter = Route::getFacadeRoot();
    $router = new Router(resolve(Dispatcher::class), app());
    config(['capell-frontend.register_home_route' => false]);
    Route::swap($router);

    try {
        require __DIR__ . '/../../routes/web.php';

        $router->getRoutes()->refreshNameLookups();

        expect(Route::has('home'))->toBeFalse()
            ->and(Route::has('capell-frontend.home'))->toBeFalse();
    } finally {
        Route::swap($originalRouter);
    }
});

it('registers the packaged frontend home route when enabled before routes boot', function (): void {
    $originalRouter = Route::getFacadeRoot();
    $router = new Router(resolve(Dispatcher::class), app());
    config(['capell-frontend.register_home_route' => true]);
    Route::swap($router);

    try {
        require __DIR__ . '/../../routes/web.php';

        $router->getRoutes()->refreshNameLookups();

        expect($router->getRoutes()->match(Request::create('/'))->getName())->toBe('capell-frontend.home');
    } finally {
        config(['capell-frontend.register_home_route' => false]);
        Route::swap($originalRouter);
    }
});
