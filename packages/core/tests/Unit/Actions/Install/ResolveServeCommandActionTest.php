<?php

declare(strict_types=1);

use Capell\Core\Actions\Install\ResolveServeCommandAction;

it('offers the serve command for a local address with nothing listening, on that port', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($server, false), strlen('127.0.0.1:'));

    expect(ResolveServeCommandAction::run('http://127.0.0.1:' . $port))->toBeNull();

    fclose($server);

    expect(ResolveServeCommandAction::run('http://127.0.0.1:' . $port))->toBe('php artisan serve --port=' . $port);
});

it('offers nothing for an address something else serves', function (?string $url): void {
    expect(ResolveServeCommandAction::run($url))->toBeNull();
})->with([null, 'https://capell.test', 'http://capell.test', 'https://localhost:9']);
