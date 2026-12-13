<?php

declare(strict_types=1);

namespace Capell\Core\Support\Filesystem;

use Illuminate\Support\Facades\File;
use RuntimeException;

final class DirectoryCreator
{
    /**
     * Another process can create the directory between the check and the mkdir: two queue workers, or
     * two web requests, writing the first file at once. mkdir then warns that the file exists, which
     * Laravel turns into an exception, so the warning is suppressed and the directory checked again.
     */
    public static function ensure(string $path, int $mode, string $failureMessage): void
    {
        if (File::isDirectory($path) || File::makeDirectory($path, $mode, true, true)) {
            return;
        }

        // The mkdir also fails when another process created the directory after the check above.
        throw_unless(is_dir($path), RuntimeException::class, $failureMessage);
    }
}
