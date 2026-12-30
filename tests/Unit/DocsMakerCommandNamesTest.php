<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('names the maker commands in the guides as they are called today', function (): void {
    $outdated = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 2) . '/docs')->name('*.md') as $guide) {
        foreach (explode("\n", $guide->getContents()) as $index => $line) {
            // A guide may name an old command to say that it is an alias.
            if (str_contains($line, 'capell:make-') && ! str_contains($line, 'deprecated')) {
                $outdated[] = $guide->getRelativePathname() . ':' . ($index + 1);
            }
        }
    }

    expect($outdated)->toBe([]);
});
