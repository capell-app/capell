<?php

declare(strict_types=1);

it('links the install guide to the hosting help and gives the memory figures of the hosting page', function (): void {
    $root = dirname(__DIR__, 2);
    $installGuide = (string) file_get_contents($root . '/docs/getting-started/install.md');
    $checklist = (string) file_get_contents($root . '/docs/operations/production-checklist.md');
    $troubleshooting = (string) file_get_contents($root . '/docs/operations/troubleshooting.md');
    $hosting = (string) file_get_contents($root . '/docs/operations/marketplace-hosting.md');
    preg_match_all('/^\|.*\| (\d+ MB)\s*\|$/m', explode('<a id="php-memory"></a>', $hosting, 2)[1] ?? '', $limits);
    preg_match('/^- .*marketplace-hosting\.md#php-memory.*$/m', $checklist, $advice);
    preg_match_all('/\d+ MB/', $advice[0] ?? '', $figures);

    expect($troubleshooting)
        ->toContain('<a id="queue-worker"></a>')
        ->toContain('<a id="scheduler"></a>')
        ->toContain('<a id="installation-logs"></a>')
        ->and($installGuide)
        ->toContain('../operations/troubleshooting.md#install-and-hosting')
        ->toContain('../operations/production-checklist.md#hosting-checklist')
        ->toContain('../operations/compatibility.md#what-capell-supports')
        ->and($checklist)
        ->toContain('troubleshooting.md#queue-worker')
        ->toContain('troubleshooting.md#scheduler')
        ->and($figures[0])->not->toBeEmpty()
        ->and(array_diff($figures[0], $limits[1]))->toBe([], 'The checklist gives a memory limit that the hosting page does not.');
});

it('keeps every section address the install guide has had, on a line that links to its new page', function (): void {
    $installGuide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/getting-started/install.md');
    $moved = [
        'try-the-demo' => 'install-matrix.md#try-the-demo',
        'existing-laravel-applications' => 'install-matrix.md#existing-laravel-applications',
        'install-into-an-existing-filament-panel' => 'install-matrix.md#install-into-an-existing-filament-panel',
        '3-run-the-cli-installer' => 'install-matrix.md#what-the-install-asks-and-changes',
        'installer-options' => 'install-matrix.md#installer-options',
        'manual-package-selection' => 'install-matrix.md#manual-package-selection',
        'paid-package-access' => 'install-matrix.md#paid-package-access',
        'hosting-checklist' => '../operations/production-checklist.md#hosting-checklist',
        'file-permissions' => '../operations/production-checklist.md#install-time-write-permissions',
        'install-time-write-permissions' => '../operations/production-checklist.md#install-time-write-permissions',
        'themes-and-frontend-assets' => '../operations/troubleshooting.md#themes-and-frontend-assets',
        'recover-missing-frontend-css' => '../operations/troubleshooting.md#recover-missing-frontend-css',
        'production-verification' => '../operations/going-live.md#verify-before-traffic',
        'troubleshooting' => '../operations/troubleshooting.md',
    ];

    foreach ($moved as $anchor => $target) {
        expect($installGuide)->toMatch('/<a id="' . $anchor . '"><\/a>.*\(' . preg_quote($target, '/') . '\)/');
    }

    foreach (['fresh-laravel-application', '1-create-and-configure-laravel', '2-install-the-free-capell-cms-packages', '4-read-the-result-correctly', '5-open-admin-and-the-public-page'] as $anchor) {
        expect($installGuide)->toContain('<a id="' . $anchor . '"></a>');
    }
});

it('leaves room for the headers of a signed-in answer in every nginx example', function (): void {
    $root = dirname(__DIR__, 2);
    $examples = 0;

    foreach ([...glob($root . '/docs/*/*.md') ?: [], ...glob($root . '/packages/*/docs/*.md') ?: []] as $guide) {
        preg_match_all('/^```nginx\n(.*?)^```/ms', (string) file_get_contents($guide), $blocks);

        foreach ($blocks[1] as $block) {
            if (! str_contains($block, 'fastcgi_pass')) {
                continue;
            }

            $examples++;
            expect($block)->toContain('fastcgi_buffer_size 32k;', 'fastcgi_buffers 16 16k;');
        }
    }

    expect($examples)->toBeGreaterThan(0);
});
