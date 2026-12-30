<?php

declare(strict_types=1);

/** @return array<string, string> path => contents */
function docsInstallGuides(): array
{
    $root = dirname(__DIR__, 2);
    $guides = [];

    foreach (glob($root . '/{docs,packages/*/docs}/{,*/,*/*/}*.md', GLOB_BRACE) ?: [] as $file) {
        $guides[substr($file, strlen($root) + 1)] = (string) file_get_contents($file);
    }

    return $guides;
}

it('names one package for each extension-install command, because it takes no more', function (): void {
    $guides = docsInstallGuides();

    expect($guides)->toHaveKey('docs/examples/music-store-cms.md');

    foreach ($guides as $path => $guide) {
        preg_match_all('/^php artisan capell:extension-install(.*)$/m', $guide, $commands);

        foreach ($commands[1] as $arguments) {
            expect(preg_match_all('~(?<=\s)[\w.<>-]+/[\w.<>-]+~', $arguments))->toBeLessThanOrEqual(1, $path . ':' . $arguments);
        }
    }
});
