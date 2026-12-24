<?php

declare(strict_types=1);

namespace Capell\Core\Support\PackageRegistry;

/**
 * Capell's own note of a removal that is running, with every package it takes along.
 *
 * The process that wrote the note holds a file lock on it, and the note counts only while somebody does. When that
 * process is killed, the operating system lets go of the lock, so a note that was left behind says nothing.
 */
final class RunningPackageRemoval
{
    private const string PREFIX = 'capell-package-removal-';

    /** @param resource|null $handle */
    private function __construct(private readonly string $path, private mixed $handle) {}

    public static function begin(string $cacheDirectory, string $package): self
    {
        self::forgetLeftovers($cacheDirectory);

        $path = $cacheDirectory . '/' . self::PREFIX . bin2hex(random_bytes(8));
        $draft = $path . '.draft';
        // "e" keeps the lock out of Composer's own process, which can outlive this one.
        $handle = is_dir($cacheDirectory) ? @fopen($draft, 'x+e') : false;

        // Locked before it gets the name others look for, so nobody ever takes a new note for a leftover.
        if ($handle === false || ! flock($handle, LOCK_EX | LOCK_NB) || ! @rename($draft, $path)) {
            // Without the note `/up` reports the change sooner, and undoing the removal can fail requests meanwhile.
            @unlink($draft);

            return new self($path, null);
        }

        $removal = new self($path, $handle);
        $removal->add([$package]);

        return $removal;
    }

    /** @return list<string> the packages of every removal that is running now */
    public static function packages(string $cacheDirectory): array
    {
        $packages = [];

        foreach (self::notes($cacheDirectory) as $path) {
            if (self::isHeld($path)) {
                $packages = [...$packages, ...explode(PHP_EOL, trim((string) @file_get_contents($path)))];
            }
        }

        return array_values(array_unique(array_filter($packages)));
    }

    public static function forgetLeftovers(string $cacheDirectory): void
    {
        foreach (self::notes($cacheDirectory) as $path) {
            if (! self::isHeld($path)) {
                @unlink($path);
            }
        }
    }

    /** @param list<string> $packages */
    public function add(array $packages): void
    {
        if (is_resource($this->handle) && $packages !== []) {
            fwrite($this->handle, implode(PHP_EOL, $packages) . PHP_EOL);
        }
    }

    public function end(): void
    {
        if (is_resource($this->handle)) {
            @unlink($this->path);
            fclose($this->handle);
        }

        $this->handle = null;
    }

    /** @return list<string> */
    private static function notes(string $cacheDirectory): array
    {
        $paths = glob($cacheDirectory . '/' . self::PREFIX . '*');

        return array_values(array_filter($paths === false ? [] : $paths, static fn (string $path): bool => ! str_ends_with($path, '.draft')));
    }

    private static function isHeld(string $path): bool
    {
        $handle = @fopen($path, 're');

        if ($handle === false) {
            return false;
        }

        $held = ! flock($handle, LOCK_SH | LOCK_NB, $wouldBlock) && $wouldBlock === 1;
        fclose($handle);

        return $held;
    }
}
