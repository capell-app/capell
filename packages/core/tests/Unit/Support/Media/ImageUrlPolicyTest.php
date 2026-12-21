<?php

declare(strict_types=1);

use Capell\Core\Support\Media\ImageUrlPolicy;

it('refuses an address a browser would load from another host', function (string $url): void {
    expect((new ImageUrlPolicy)->allows($url, ['images.unsplash.com'], true))->toBeFalse();
})->with([
    'backslash before the at sign' => ['https://evil.test\\@images.unsplash.com/a.jpg'],
    'backslash after the scheme' => ['https:\\\\evil.test/a.jpg'],
    'relative path with a backslash' => ['/\\evil.test/a.jpg'],
    'relative path with a tab' => ["/\t/evil.test/a.jpg"],
    'relative path with a line break' => ["/\n/evil.test/a.jpg"],
    'null byte in the host' => ["https://images.unsplash.com\0.evil.test/a.jpg"],
    'allowed host as the user name' => ['https://images.unsplash.com@evil.test/a.jpg'],
]);

it('still allows ordinary addresses', function (string $url): void {
    expect((new ImageUrlPolicy)->allows($url, ['images.unsplash.com'], true))->toBeTrue();
})->with([
    'allowed host' => ['https://images.unsplash.com/photo-1?w=800&q=80'],
    'subdomain of an allowed host' => ['https://cdn.images.unsplash.com/a.jpg'],
    'surrounding spaces' => [" https://images.unsplash.com/a.jpg\n"],
    'relative path' => ['/storage/a.jpg'],
]);
