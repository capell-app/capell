<?php

declare(strict_types=1);

use Capell\Core\Models\SiteDomain;
use Capell\Frontend\Actions\WarmCriticalFrontendPagesAction;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

it('warms every enabled default site homepage through the application kernel', function (): void {
    $domain = static fn (string $host): SiteDomain => SiteDomain::factory()
        ->enabled()
        ->default()
        ->create(['scheme' => 'https', 'domain' => $host, 'path' => '/']);
    $domain('runtime-refresh.test');
    $domain('second-refresh.test');
    // None of these has a homepage that visitors reach first.
    $domain('disabled-domain.test')->update(['status' => false]);
    $domain('second-domain.test')->update(['default' => false]);
    $domain('disabled-site.test')->site->update(['status' => false]);

    $kernel = Mockery::mock(Kernel::class);
    $requestedHosts = [];
    $kernel->shouldReceive('handle')
        ->andReturnUsing(function (Request $request) use (&$requestedHosts): Response {
            $requestedHosts[] = $request->getSchemeAndHttpHost() . $request->getPathInfo();

            return new Response('warm');
        });
    $kernel->shouldReceive('terminate');

    new WarmCriticalFrontendPagesAction($kernel)->warm();

    expect($requestedHosts)->toEqualCanonicalizing(['https://runtime-refresh.test/', 'https://second-refresh.test/']);
});

it('accepts an intentional authentication challenge from a locked site', function (): void {
    SiteDomain::factory()
        ->enabled()
        ->default()
        ->create([
            'scheme' => 'https',
            'domain' => 'locked-runtime-refresh.test',
            'path' => '/',
        ]);
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->once()->andReturn(new Response('locked', Response::HTTP_UNAUTHORIZED));
    $kernel->shouldReceive('terminate')->once();

    new WarmCriticalFrontendPagesAction($kernel)->warm();
});

it('fails the warm stage when a critical homepage is unhealthy', function (): void {
    SiteDomain::factory()
        ->enabled()
        ->default()
        ->create([
            'scheme' => 'https',
            'domain' => 'broken-runtime-refresh.test',
            'path' => '/',
        ]);
    $kernel = Mockery::mock(Kernel::class);
    $kernel->shouldReceive('handle')->once()->andReturn(new Response('failed', Response::HTTP_INTERNAL_SERVER_ERROR));
    $kernel->shouldReceive('terminate')->once();

    expect(function () use ($kernel): void {
        new WarmCriticalFrontendPagesAction($kernel)->warm();
    })
        ->toThrow(RuntimeException::class, 'returned HTTP 500');
});
