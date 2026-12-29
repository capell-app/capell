<?php

declare(strict_types=1);

/*
 * Composer and Packagist show a package's author to everyone, so no package names a person or a personal address.
 */
it('names Capell, and nobody else, as the author of every package', function (): void {
    $root = dirname(__DIR__, 4);
    $files = [$root . '/composer.json', ...(glob($root . '/packages/*/composer.json') ?: [])];
    $others = [];

    expect(count($files))->toBeGreaterThan(1);

    foreach ($files as $file) {
        $authors = data_get(json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR), 'authors');
        $named = is_array($authors)
            ? array_map(fn (mixed $author): array => [data_get($author, 'name'), data_get($author, 'email')], $authors)
            : [];

        if ($named !== [['Capell', 'appcapello@gmail.com']]) {
            $others[] = substr($file, strlen($root) + 1) . ': ' . json_encode($authors);
        }
    }

    expect($others)->toBe([]);
});
