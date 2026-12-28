<?php

declare(strict_types=1);

use Capell\Marketplace\Actions\EvaluateMarketplaceEnvironmentReadinessAction;
use Illuminate\Support\Facades\Cache;

it('keeps every marketplace readiness remediation anchor documented', function (): void {
    $root = dirname(__DIR__, 2);
    $hosting = (string) file_get_contents($root . '/docs/operations/marketplace-hosting.md');

    Cache::flush();
    $checks = resolve(EvaluateMarketplaceEnvironmentReadinessAction::class)->handle(
        processExecutionAvailable: false,
        phpBinaryResolvable: false,
        composerBinaryResolvable: false,
    )->checks;

    expect($checks)->not->toBeEmpty();

    foreach ($checks as $check) {
        // A check that passed here links to the same place when it fails on another host.
        $anchor = $check->docsAnchor ?? str_replace('_', '-', $check->key);
        expect($hosting)->toContain('<a id="' . $anchor . '"></a>');
    }
});

it('does not document the removed marketplace domain verification flow', function (): void {
    $root = dirname(__DIR__, 2);

    foreach ([
        'docs/operations/debugging-marketplace.md',
        'docs/operations/troubleshooting.md',
        'docs/operations/index.md',
        'docs/packages/extension-troubleshooting.md',
        'docs/reference/architecture-diagrams.md',
        'docs/development/screenshot-state-guide.md',
        'packages/core/README.md',
    ] as $path) {
        $contents = strtolower((string) file_get_contents($root . '/' . $path));

        expect($contents)
            ->not->toContain('domain verification')
            ->not->toContain('marketplace_registration_sessions')
            ->not->toContain('.well-known/capell/marketplace');
    }
});

it('keeps every consumer boost skill free of internal repository language', function (): void {
    $root = dirname(__DIR__, 2);
    $files = array_merge(
        glob($root . '/packages/core/resources/boost/skills/*/SKILL.md') ?: [],
        glob($root . '/packages/core/resources/boost/skills/*/references/*.md') ?: [],
    );

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        expect((string) file_get_contents($file))
            ->not->toContain('capell-4')
            ->not->toContain('capell-packages-4')
            ->not->toContain('monorepo')
            ->not->toContain('/Users/')
            ->not->toContain('./capell');
    }
});
