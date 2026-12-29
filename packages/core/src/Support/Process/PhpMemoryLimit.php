<?php

declare(strict_types=1);

namespace Capell\Core\Support\Process;

use Capell\Core\Support\Filesystem\HostPathProbe;

/** Gives a PHP process the memory limit of the command that starts it, so `php -d memory_limit=…` counts for the whole run. */
final class PhpMemoryLimit
{
    /** PHP's own value where no ini file names one. */
    private const string DEFAULT = '128M';

    /** @return list<string> Nothing when the limit comes from php.ini, which the new process reads for itself. */
    public static function arguments(): array
    {
        // A web server's limit says nothing about the command line.
        if (PHP_SAPI !== 'cli') {
            return [];
        }

        $atStart = get_cfg_var('memory_limit');

        return is_string($atStart) && $atStart !== '' && $atStart !== self::fromIniFiles()
            ? ['-d', 'memory_limit=' . $atStart]
            : [];
    }

    private static function fromIniFiles(): string
    {
        $limit = self::DEFAULT;
        $files = [(string) php_ini_loaded_file(), ...explode(',', (string) php_ini_scanned_files())];

        // Read in PHP's own order: the last file that names the limit wins.
        foreach (array_filter(array_map(trim(...), $files)) as $file) {
            $settings = HostPathProbe::isReadable($file) ? parse_ini_file($file, scanner_mode: INI_SCANNER_RAW) : false;
            $limit = is_array($settings) && is_string($settings['memory_limit'] ?? null) ? $settings['memory_limit'] : $limit;
        }

        return $limit;
    }
}
