<?php

declare(strict_types=1);
use Illuminate\Support\Arr;
use Symfony\Component\Finder\Finder;

// `__()` returns a plural line untouched, so the screen prints "{1} ...|[2,*] ...".
it('never reads a plural translation line with __()', function (): void {
    $root = dirname(__DIR__, 4);
    $plural = [];

    foreach (glob($root . '/packages/*/resources/lang/en/*.php') ?: [] as $file) {
        $package = basename(dirname($file, 4));

        foreach (Arr::dot((array) require $file) as $key => $line) {
            if (is_string($line) && preg_match('/(^|\|)\s*(\{\d+\}|\[\d+,)/', $line) === 1) {
                $plural['capell-' . $package . '::' . basename($file, '.php') . '.' . $key] = true;

                if ($package === 'core') {
                    $plural['capell::' . basename($file, '.php') . '.' . $key] = true;
                }
            }
        }
    }

    $offenders = [];
    $sources = Finder::create()
        ->files()
        ->name('*.php')
        ->in(glob($root . '/packages/*/{src,resources/views}', GLOB_BRACE) ?: []);

    foreach ($sources as $source) {
        preg_match_all('/(?<![\w>])(?:__|trans)\(\s*\'([\w-]+::[\w.-]+)\'/', $source->getContents(), $matches);

        foreach ($matches[1] as $key) {
            if (isset($plural[$key])) {
                $offenders[] = str_replace($root . '/', '', $source->getPathname()) . ' ' . $key;
            }
        }
    }

    expect($plural)->not->toBeEmpty()
        ->and($offenders)->toBe([]);
});
