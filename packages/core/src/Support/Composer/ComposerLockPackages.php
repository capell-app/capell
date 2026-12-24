<?php

declare(strict_types=1);

namespace Capell\Core\Support\Composer;

/** The packages a composer.lock asks for, in either section, with the names they replace or provide. */
final class ComposerLockPackages
{
    /** @return array<string, string>|null name in small letters => name as written; null when there is no readable lock file */
    public static function read(string $lockPath): ?array
    {
        $contents = is_file($lockPath) ? @file_get_contents($lockPath) : false;

        return $contents === false ? null : self::parse($contents);
    }

    /** @return array<string, string>|null */
    public static function parse(string $contents): ?array
    {
        $lock = json_decode($contents, true);

        if (! is_array($lock) || ! is_array($lock['packages'] ?? null)) {
            return null;
        }

        $names = [];

        foreach ([...$lock['packages'], ...(array) ($lock['packages-dev'] ?? [])] as $package) {
            if (! is_array($package)) {
                continue;
            }

            if (! is_string($package['name'] ?? null)) {
                continue;
            }

            foreach ([$package['name'], ...array_keys((array) ($package['replace'] ?? [])), ...array_keys((array) ($package['provide'] ?? []))] as $name) {
                $names[strtolower((string) $name)] = (string) $name;
            }
        }

        return $names;
    }
}
