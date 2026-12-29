<?php

declare(strict_types=1);

// Loaded before every PHP program of a measured installation (auto_prepend_file): notes the peak memory of each
// Artisan command, so scripts/first-page-timing.sh --memory-peak can name the one that needs too much. Commands that
// Composer starts, such as package:discover, are left out: Composer gives them a memory limit of its own.
register_shutdown_function(static function (): void {
    $file = getenv('CAPELL_MEMORY_PEAKS');
    $arguments = array_values(array_map(strval(...), (array) ($_SERVER['argv'] ?? [])));

    if (! is_string($file) || $file === '' || basename($arguments[0] ?? '') !== 'artisan' || getenv('COMPOSER_DEV_MODE') !== false) {
        return;
    }

    $command = implode(' ', array_slice($arguments, 1, 2));
    file_put_contents($file, sprintf("%d\t%s\t%s\n", (int) ceil(memory_get_peak_usage(true) / 1048576), ini_get('memory_limit'), $command), FILE_APPEND | LOCK_EX);
});
