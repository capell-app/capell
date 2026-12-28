<?php

declare(strict_types=1);

use Capell\Core\Actions\UpdateTailwindClassesFileAction;
use Illuminate\Support\Facades\File;

it('adds classes to the tailwind safelist file, each once, and keeps those already there', function (): void {
    $directory = sys_get_temp_dir() . '/capell-tailwind-' . bin2hex(random_bytes(8));
    $originalStoragePath = storage_path();
    app()->useStoragePath($directory);

    try {
        new UpdateTailwindClassesFileAction()->handle(['main-class', 'wide']);
        new UpdateTailwindClassesFileAction()->handle(['wide', 'narrow']);

        expect(explode("\n", File::get($directory . '/capell/tailwind-classes.txt')))
            ->toEqualCanonicalizing(['main-class', 'wide', 'narrow']);
    } finally {
        app()->useStoragePath($originalStoragePath);
        File::deleteDirectory($directory);
    }
});
