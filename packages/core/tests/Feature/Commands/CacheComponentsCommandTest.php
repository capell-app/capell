<?php

declare(strict_types=1);

use Capell\Core\Facades\CapellCore;
use Illuminate\Support\Facades\File;

it('writes the registered components to a cache file that the next request can read', function (): void {
    $directory = sys_get_temp_dir() . '/capell-cache-components-' . uniqid();
    config(['capell.cache_path' => $directory]);
    CapellCore::registerComponent('section', 'Example', 'example.cached-component');

    try {
        artisanCommand('capell:cache-components')->assertExitCode(0)->run();

        $files = File::files($directory);

        expect($files)->toHaveCount(1)
            ->and(json_encode(require $files[0]->getPathname(), JSON_THROW_ON_ERROR))->toContain('example.cached-component');
    } finally {
        File::deleteDirectory($directory);
    }
});
