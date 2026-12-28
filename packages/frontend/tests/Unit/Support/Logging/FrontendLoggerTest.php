<?php

declare(strict_types=1);

use Capell\Frontend\Support\Logging\FrontendLogger;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Monolog\Handler\NullHandler;

it('preserves supplied context and appends the caller without synthetic request state', function (): void {
    config()->set('logging.channels.capell', ['driver' => 'monolog', 'handler' => NullHandler::class]);

    $logged = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message;
    });

    (new FrontendLogger)->warning('Frontend warning', ['site_id' => 42]);

    expect($logged)->toHaveCount(1)
        ->and($logged[0]->level)->toBe('warning')
        ->and($logged[0]->message)->toBe('Frontend warning')
        ->and($logged[0]->context['site_id'])->toBe(42)
        ->and($logged[0]->context)->not->toHaveKey('request_id')
        ->and($logged[0]->context['caller']['class'])->toBe($this::class);
});

it('names the file and line that wrote the entry', function (): void {
    config()->set('logging.channels.capell', ['driver' => 'monolog', 'handler' => NullHandler::class]);
    config()->set('capell-frontend.debug_log', true);

    $entries = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $message) use (&$entries): void {
        $entries[$message->message] = $message->context['caller'];
    });
    $frontendLogger = new FrontendLogger;

    $warningLine = __LINE__ + 1;
    $frontendLogger->warning('direct');
    // log() passes through info(), so one more step lies inside the logger.
    $logLine = __LINE__ + 1;
    $frontendLogger->log('through another method');

    expect($entries['direct'])->toMatchArray(['file' => __FILE__, 'line' => $warningLine])
        ->and($entries['through another method'])->toMatchArray(['file' => __FILE__, 'line' => $logLine]);
});
