<?php

declare(strict_types=1);

use Capell\Core\Actions\VisitUrlAction;
use Capell\Core\Exceptions\UrlVisitFailedException;
use Capell\Core\Models\SiteDomain;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

it('visits the provided url and does not log on success', function (): void {
    SiteDomain::factory()->createOne(['domain' => '93.184.216.34', 'status' => true]);

    Http::fake([
        'https://93.184.216.34' => Http::response('OK', 200),
    ]);
    Log::spy();

    VisitUrlAction::run('https://93.184.216.34');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://93.184.216.34');

    Log::shouldNotHaveReceived('info');
});

it('logs when visiting a url returns a non-OK response', function (): void {
    SiteDomain::factory()->createOne(['domain' => '93.184.216.35', 'status' => true]);

    Http::fake([
        'https://93.184.216.35' => Http::response('Not found', 404),
    ]);
    Log::spy();

    expect(fn () => VisitUrlAction::run('https://93.184.216.35'))->toThrow(UrlVisitFailedException::class, 'HTTP 404');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://93.184.216.35');

    Log::shouldHaveReceived('info')->once()->with('Problem accessing url', ['url' => 'https://93.184.216.35', 'status' => 404]);
});

it('fails invalid urls without logging an HTTP response', function (): void {
    Http::fake();
    Log::spy();

    expect(fn () => VisitUrlAction::run('not-a-domain'))->toThrow(UrlVisitFailedException::class);

    Http::assertNothingSent();
    Log::shouldNotHaveReceived('info');
});

it('rejects urls with disallowed schemes', function (): void {
    Http::fake();
    Log::spy();

    expect(fn () => VisitUrlAction::run('file:///etc/passwd'))->toThrow(UrlVisitFailedException::class);

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once()->with('VisitUrlAction: rejected non-http(s) url', ['url' => 'file:///etc/passwd', 'scheme' => 'file']);
});

it('rejects urls with no scheme', function (): void {
    Http::fake();
    Log::spy();

    expect(fn () => VisitUrlAction::run('not-a-url'))->toThrow(UrlVisitFailedException::class);

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once();
});

it('applies a connect and request timeout', function (): void {
    SiteDomain::factory()->createOne(['domain' => '93.184.216.34', 'status' => true]);

    $limits = [];
    Http::fake(function (Request $request, array $options) use (&$limits): PromiseInterface {
        $limits[$request->url()] = [$options['connect_timeout'], $options['timeout']];

        return Http::response('', 200);
    });

    VisitUrlAction::run('https://93.184.216.34');

    expect($limits)->toHaveKey('https://93.184.216.34');

    [$connectTimeout, $requestTimeout] = $limits['https://93.184.216.34'];

    expect($connectTimeout)->toBeGreaterThan(0)->toBeLessThanOrEqual(5)
        ->and($requestTimeout)->toBeGreaterThan(0)->toBeLessThanOrEqual(15);
});
