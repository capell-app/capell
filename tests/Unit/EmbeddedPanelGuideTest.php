<?php

declare(strict_types=1);

it('names stylesheet folders that exist in the package the guide installs', function (): void {
    $root = dirname(__DIR__, 2);
    $guide = (string) file_get_contents($root . '/docs/admin/embedded-panel.md');

    // capell-app/capell is this repository, so a path inside it is a path from the repository root.
    preg_match_all('#^\s*@source \'(?:\.\./)+vendor/([^*]+)/\*\*#m', $guide, $matches);

    expect($guide)->toContain("composer require capell-app/capell\n")
        ->and($matches[1])->not->toBeEmpty();

    foreach ($matches[1] as $path) {
        expect($path)->toStartWith('capell-app/capell/')
            ->and(is_dir($root . '/' . substr($path, strlen('capell-app/capell/'))))->toBeTrue($path);
    }
});

it('gives the stylesheet line for the visual editor and the way past a locked package', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/admin/embedded-panel.md');

    expect($guide)
        ->toContain("@source '../../../../vendor/capell-app/layout-builder/resources/views/**/*.blade.php';")
        ->toContain('add `-W` to the first command');
});
