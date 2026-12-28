<?php

declare(strict_types=1);

use Capell\Core\Support\Dataset\DatasetPublisher;

it('gives an existing directory one trailing separator and any other path null', function (): void {
    $svc = new DatasetPublisher;

    expect($svc->normalizePath(null))->toBeNull();
    expect($svc->normalizePath(''))->toBeNull();
    expect($svc->normalizePath('0'))->toBeNull();
    expect($svc->normalizePath(__DIR__ . '/no-such-directory'))->toBeNull();
    expect($svc->normalizePath(__DIR__))->toBe(realpath(__DIR__) . DIRECTORY_SEPARATOR);
    expect($svc->normalizePath(__DIR__ . DIRECTORY_SEPARATOR))->toBe(realpath(__DIR__) . DIRECTORY_SEPARATOR);
});

it('accepts migrations and settings as the only dataset types', function (): void {
    $svc = new DatasetPublisher;

    expect($svc->validateType('migrations'))->toBeTrue();
    expect($svc->validateType('settings'))->toBeTrue();
    expect($svc->validateType('other'))->toBeFalse();
});
