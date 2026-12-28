<?php

declare(strict_types=1);

use Capell\Frontend\Support\Logging\FrontendLogger;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

it('preserves supplied context and appends the caller without synthetic request state', function (): void {
    config()->set('logging.channels.capell');

    $logger = Mockery::mock(LoggerInterface::class);

    Log::shouldReceive('getLogger')
        ->once()
        ->andReturn($logger);

    $logger->shouldReceive('warning')
        ->once()
        ->with('Frontend warning', Mockery::on(fn (array $context): bool => $context['site_id'] === 42
                && ! array_key_exists('request_id', $context)
                && is_array($context['caller'])
                && is_string($context['caller']['file'])
                && is_int($context['caller']['line'])));

    (new FrontendLogger)->warning('Frontend warning', ['site_id' => 42]);
});

it('names the file and line that wrote the entry', function (): void {
    config()->set('logging.channels.capell');
    config()->set('capell-frontend.debug_log', true);

    $entries = [];
    $logger = Mockery::mock(LoggerInterface::class);
    $logger->shouldReceive('warning', 'info')->andReturnUsing(function (string $message, array $context) use (&$entries): void {
        $entries[$message] = $context['caller'];
    });
    Log::shouldReceive('getLogger')->andReturn($logger);
    $frontendLogger = new FrontendLogger;

    $warningLine = __LINE__ + 1;
    $frontendLogger->warning('direct');
    // log() passes through info(), so one more step lies inside the logger.
    $logLine = __LINE__ + 1;
    $frontendLogger->log('through another method');

    expect($entries['direct'])->toMatchArray(['file' => __FILE__, 'line' => $warningLine])
        ->and($entries['through another method'])->toMatchArray(['file' => __FILE__, 'line' => $logLine]);
});
