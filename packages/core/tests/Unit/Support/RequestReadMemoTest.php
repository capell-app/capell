<?php

declare(strict_types=1);

use Capell\Core\Support\Permissions\GlobalAdminRequestState;
use Capell\Core\Support\Permissions\RequestReadMemo;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;

function bindRoutedRequest(string $method = 'GET', array $headers = []): Request
{
    foreach (DB::getConnections() as $connection) {
        $connection->forgetRecordModificationState();
    }

    $request = Request::create('/admin', $method);
    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }

    $request->setRouteResolver(static fn (): Route => new Route($method, '/admin', []));

    app()->instance('request', $request);

    return $request;
}

it('answers once for a routed request', function (): void {
    bindRoutedRequest();
    $calls = 0;
    $ask = static function () use (&$calls): int {
        return RequestReadMemo::remember('question', static function () use (&$calls): int {
            return ++$calls;
        });
    };

    expect($ask())->toBe(1)->and($ask())->toBe(1)->and($calls)->toBe(1);
});

it('keeps separate answers for separate questions', function (): void {
    bindRoutedRequest();

    expect(RequestReadMemo::remember('a', static fn (): string => 'one'))->toBe('one')
        ->and(RequestReadMemo::remember('b', static fn (): string => 'two'))->toBe('two');
});

it('asks again once the request has written to the database', function (): void {
    $request = bindRoutedRequest();
    $calls = 0;
    $ask = static function () use (&$calls): int {
        return RequestReadMemo::remember('question', static function () use (&$calls): int {
            return ++$calls;
        });
    };

    $ask();
    $request->attributes->set(GlobalAdminRequestState::class, true);

    expect($ask())->toBe(2)->and($ask())->toBe(3);
});

it('keeps nothing without a routed request', function (): void {
    bindRoutedRequest()->setRouteResolver(static fn (): null => null);
    $calls = 0;

    $ask = static function () use (&$calls): int {
        return RequestReadMemo::remember('question', static function () use (&$calls): int {
            return ++$calls;
        });
    };
    $ask();
    $ask();
    $ask();

    expect($calls)->toBe(3);
});

it('keeps nothing for a plain POST', function (): void {
    bindRoutedRequest('POST');
    $calls = 0;
    $ask = static function () use (&$calls): int {
        return RequestReadMemo::remember('question', static function () use (&$calls): int {
            return ++$calls;
        });
    };
    $ask();
    $ask();

    expect($calls)->toBe(2);
});

it('answers once for a Livewire update that has not written', function (): void {
    bindRoutedRequest('POST', ['X-Livewire' => 'true']);
    $calls = 0;
    $ask = static function () use (&$calls): int {
        return RequestReadMemo::remember('question', static function () use (&$calls): int {
            return ++$calls;
        });
    };
    $ask();
    $ask();

    expect($calls)->toBe(1);
});

it('asks again when a connection reports a write even with no attribute set', function (): void {
    bindRoutedRequest();
    $calls = 0;
    $ask = static function () use (&$calls): int {
        return RequestReadMemo::remember('question', static function () use (&$calls): int {
            return ++$calls;
        });
    };
    $ask();
    DB::connection()->recordsHaveBeenModified();
    $ask();

    expect($calls)->toBe(2);
    DB::connection()->forgetRecordModificationState();
});
