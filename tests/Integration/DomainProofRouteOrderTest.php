<?php

declare(strict_types=1);

use Capell\Marketplace\Providers\MarketplaceServiceProvider;
use Capell\Marketplace\Support\DomainProof\DomainProofChallengeStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

it('serves the domain proof route ahead of the frontend page catch-all', function (): void {
    // Pin every input the 404 branch reads, so the result never depends on the worker's env or leftover state.
    $host = 'proof.example.test';
    config(['app.url' => 'http://' . $host, 'cache.default' => 'array']);
    Cache::forgetDriver('array');
    Cache::flush();
    $this->travelTo(now()->startOfSecond());

    $this->app->register(MarketplaceServiceProvider::class);
    Route::getRoutes()->refreshNameLookups();
    $token = Str::random(64);

    $proofRoute = Route::getRoutes()->match(Request::create('/.well-known/capell-domain-proof/' . $token));
    $pageRoute = Route::getRoutes()->match(Request::create('/about-us'));

    // The catch-all is really registered, so the match above proves precedence over it.
    expect($pageRoute->getName())->toBe('capell-frontend.page')
        ->and($proofRoute->getName())->toBe('capell-marketplace.domain-proof');

    resolve(DomainProofChallengeStore::class)->rememberFromResponse([
        'token' => $token,
        'host' => $host,
        'expires_at' => now()->addMinutes(5)->toIso8601String(),
    ]);

    $response = $this->get('http://' . $host . '/.well-known/capell-domain-proof/' . $token);

    $context = sprintf(
        'status=%d host=%s app.url=%s cache.default=%s store_holds=%s',
        $response->baseResponse->getStatusCode(),
        $host,
        (string) config('app.url'),
        (string) config('cache.default'),
        resolve(DomainProofChallengeStore::class)->holds($token, $host) ? 'yes' : 'no',
    );

    expect($response->baseResponse->getStatusCode())->toBe(200, $context)
        ->and(trim((string) $response->baseResponse->getContent()))->toBe($token, $context);
});
