<?php

declare(strict_types=1);

namespace Capell\Core\Exceptions;

use RuntimeException;

/** The site answers without a package that composer.lock asks for. It is logged once, not on every request. */
final class PackagesLeftOutException extends RuntimeException
{
    private const string LOGGED_PREFIX = 'capell-left-out-';

    private string $loggedPath = '';

    /** @param list<string> $packages */
    public static function named(array $packages, string $cacheDirectory): self
    {
        $exception = new self(self::describe($packages));
        $exception->loggedPath = $cacheDirectory . '/' . self::LOGGED_PREFIX . hash('xxh128', implode(',', $packages));

        return $exception;
    }

    /** @param list<string> $packages */
    public static function describe(array $packages): string
    {
        return sprintf(
            'composer.lock asks for %s, but the files are missing or cannot be read. If Composer is not still at work, run composer reinstall %s.',
            implode(', ', $packages),
            implode(' ', $packages),
        );
    }

    /** Called when the package list has been built, so that the next time is logged again. */
    public static function forgetLogged(string $cacheDirectory): void
    {
        $paths = glob($cacheDirectory . '/' . self::LOGGED_PREFIX . '*');
        array_map(unlink(...), $paths === false ? [] : $paths);
    }

    /** Laravel writes the exception to the log only when this returns false. */
    public function report(): bool
    {
        $handle = @fopen($this->loggedPath, 'x');

        if ($handle === false) {
            return is_file($this->loggedPath);
        }

        fclose($handle);

        return false;
    }
}
