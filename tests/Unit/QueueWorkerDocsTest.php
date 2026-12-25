<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('prints every worker command with a memory limit', function (): void {
    $root = dirname(__DIR__, 2);
    $files = Finder::create()->files()->name(['*.md', '*.yaml'])->notPath('vendor')
        ->in([$root . '/docs', $root . '/tests/fixtures/container-quickstart', ...(glob($root . '/packages/*/docs') ?: []), ...(glob($root . '/packages/*/resources') ?: [])]);
    $commands = 0;
    $without = [];

    foreach ($files as $file) {
        foreach (explode("\n", $file->getContents()) as $number => $line) {
            // A command to copy starts its line or names the program first; a sentence about queue:work does not.
            if (preg_match('/^\s*(ExecStart=|command[:=]\s*)?(\S*php) \S*artisan queue:work/', $line) !== 1) {
                continue;
            }

            $commands++;

            if (! str_contains($line, '--memory=')) {
                $without[] = $file->getRelativePathname() . ':' . ($number + 1);
            }
        }
    }

    expect($without)->toBe([])->and($commands)->toBeGreaterThan(5);
});
