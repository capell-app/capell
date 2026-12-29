<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

it('removes the cache file that the cache command wrote', function (): void {
    $directory = sys_get_temp_dir() . '/capell-clear-components-' . uniqid();
    config(['capell.cache_path' => $directory]);

    try {
        artisanCommand('capell:cache-components')->assertExitCode(0)->run();
        expect(File::files($directory))->not->toBe([]);

        artisanCommand('capell:clear-components-cache')->assertExitCode(0)->run();
        expect(File::files($directory))->toBe([]);
    } finally {
        File::deleteDirectory($directory);
    }
});
