<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Filament puts a plain number from `lg` upwards, but a number that a closure returns on every
 * width. A phone then gets a second column nobody asked for, and the other fields shrink to
 * nothing. A closure names the widths instead: ['default' => 1, 'lg' => 2].
 */
it('names the widths when a closure decides how many columns a field takes', function (): void {
    $files = Finder::create()->files()->in(glob(dirname(__DIR__, 3) . '/*/src', GLOB_ONLYDIR) ?: [])->name('*.php');
    $found = [];

    foreach ($files as $file) {
        if (preg_match('/->columnSpan\(\s*(?:static\s+)?(?:fn|function)\b[^:]*\)\s*:\s*\??int\b/', $file->getContents()) === 1) {
            $found[] = $file->getFilename();
        }
    }

    expect($files->count())->toBeGreaterThan(500)
        ->and($found)->toBe([]);
});
