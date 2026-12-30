<?php

declare(strict_types=1);

/**
 * A newcomer lands on the repository's README, or on the README Packagist shows for Core, Admin or
 * Frontend. Whichever it is, the package it tells them to require before `capell:install` is the same one.
 */
it('names one package to start a site with on every page a newcomer lands on', function (string $page): void {
    $text = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $page);

    // A require that is followed at once by the install command is the page's answer to "how do I start?".
    preg_match_all('/composer require (capell-app\/[a-z-]+)(?=.{0,80}?php artisan capell:install)/s', $text, $starts);

    expect(array_values(array_unique($starts[1])))->toBe(['capell-app/capell']);
})->with([
    'README.md',
    'packages/core/README.md',
    'packages/admin/README.md',
    'packages/frontend/README.md',
    'packages/marketplace/README.md',
    'packages/core/docs/overview.md',
    'packages/admin/docs/overview.md',
    'packages/frontend/docs/overview.md',
    'packages/marketplace/docs/overview.md',
]);

it('sends a person who finds one part on Packagist to the package that brings all of them', function (string $package): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/packages/' . $package . '/composer.json'), true);

    expect($composer['description'] ?? '')->toContain('capell-app/capell');
})->with(['core', 'admin', 'frontend', 'marketplace']);
