<?php

declare(strict_types=1);

namespace Capell\Core\Support\Filesystem;

use Closure;

/**
 * Filesystem checks on paths that may lie outside the site, such as PHP and Composer binaries, system directories,
 * the user's home or the temp directory.
 *
 * Hosts often limit PHP with open_basedir, and under PHP-FPM that limit usually covers only the site's own
 * directories. PHP then raises a warning for any check on a path outside it, and Laravel turns the warning into an
 * exception that fails the whole request. Here a path PHP may not inspect counts as not found, so callers fall back
 * as they would for a missing path. Paths the site owns (base_path(), storage_path() and so on) do not need this.
 */
final class HostPathProbe
{
    public static function isFile(string $path): bool
    {
        return self::quietly(static fn (): bool => is_file($path), false);
    }

    public static function isDirectory(string $path): bool
    {
        return self::quietly(static fn (): bool => is_dir($path), false);
    }

    public static function exists(string $path): bool
    {
        return self::quietly(static fn (): bool => file_exists($path), false);
    }

    /**
     * On Windows any existing file counts, because PHP cannot read the executable bit there.
     */
    public static function isExecutableFile(string $path): bool
    {
        return self::quietly(
            static fn (): bool => is_file($path) && (DIRECTORY_SEPARATOR === '\\' || is_executable($path)),
            false,
        );
    }

    public static function isExecutable(string $path): bool
    {
        return self::quietly(static fn (): bool => is_executable($path), false);
    }

    public static function isLink(string $path): bool
    {
        return self::quietly(static fn (): bool => is_link($path), false);
    }

    public static function isWritable(string $path): bool
    {
        return self::quietly(static fn (): bool => is_writable($path), false);
    }

    public static function isReadable(string $path): bool
    {
        return self::quietly(static fn (): bool => is_readable($path), false);
    }

    public static function realpath(string $path): string|false
    {
        return self::quietly(static fn (): string|false => realpath($path), false);
    }

    /**
     * @return array<int|string, int>|false
     */
    public static function stat(string $path): array|false
    {
        return self::quietly(static fn (): array|false => stat($path), false);
    }

    /**
     * @return array<int|string, int>|false
     */
    public static function lstat(string $path): array|false
    {
        return self::quietly(static fn (): array|false => lstat($path), false);
    }

    public static function modifiedAt(string $path): int|false
    {
        return self::quietly(static fn (): int|false => filemtime($path), false);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $check
     * @param  TResult  $whenRefused
     * @return TResult
     */
    private static function quietly(Closure $check, mixed $whenRefused): mixed
    {
        $refused = false;
        set_error_handler(static function () use (&$refused): bool {
            $refused = true;

            return true;
        });

        try {
            $result = $check();
        } finally {
            restore_error_handler();
        }

        return $refused ? $whenRefused : $result;
    }
}
