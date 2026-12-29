<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('prints every worker command with a memory limit, and a higher one for PHP itself', function (): void {
    $root = dirname(__DIR__, 2);
    $files = Finder::create()->files()->name(['*.md', '*.yaml'])->notPath('vendor')
        ->in([$root . '/docs', $root . '/tests/fixtures/container-quickstart', ...(glob($root . '/packages/*/docs') ?: []), ...(glob($root . '/packages/*/resources') ?: [])]);
    $commands = 0;
    $without = [];

    foreach ($files as $file) {
        foreach (explode("\n", $file->getContents()) as $number => $line) {
            // A command to copy starts its line or names the program first; a sentence about queue:work does not.
            if (preg_match('/^\s*(ExecStart=|command[:=]\s*)?(\S*php)( -d \S+)* \S*artisan queue:work/', $line) !== 1) {
                continue;
            }

            $commands++;

            $worker = preg_match('/ --memory=(\d+)/', $line, $matches) === 1 ? (int) $matches[1] : 0;
            $php = preg_match('/ -d memory_limit=(\d+)M /', $line, $matches) === 1 ? (int) $matches[1] : 0;

            if ($worker === 0 || $php <= $worker) {
                $without[] = $file->getRelativePathname() . ':' . ($number + 1);
            }
        }
    }

    expect($without)->toBe([])->and($commands)->toBeGreaterThan(0);
});
