<?php

declare(strict_types=1);

namespace Capell\Core\Support\Install;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Bootstrap\HandleExceptions;

/**
 * Has the installer end with the command to run when PHP stops it for want of memory.
 *
 * Hardly anything can run at that point: a fatal error leaves everything the program held in place, and a
 * second one ends the program without another word. Laravel first lets go of its reserved memory and then
 * asks for its error handler. That request is the moment to act: the closing words get room to be written,
 * and the advice is put after everything else PHP and Laravel print.
 */
final class OutOfMemoryAdvice
{
    private const int ROOM_FOR_CLOSING_WORDS = 32 * 1024 * 1024;

    /** Laravel keeps 32 KB, too little to load even the class that describes the error. */
    private const int RESERVED_BYTES = 1024 * 1024;

    private static ?string $advice = null;

    /**
     * @param  string|null  $resumeCommand  The command to run next, or null in a step: that repeats PHP's own words for the installer to read.
     * @param  InstallHelp|null  $help  Written down now, because nothing can be put together once the memory is gone.
     */
    public static function arm(?string $resumeCommand, ?InstallHelp $help = null): void
    {
        $wasArmed = self::$advice !== null;
        self::$advice = $resumeCommand === null ? '' : ltrim($help?->toText() . PHP_EOL . PHP_EOL . InstallMemory::advice($resumeCommand));
        HandleExceptions::$reservedMemory = str_repeat('x', self::RESERVED_BYTES);

        if ($wasArmed) {
            return;
        }

        app()->beforeResolving(ExceptionHandler::class, static function (): void {
            $error = error_get_last();

            if (self::$advice === null || $error === null || $error['type'] !== E_ERROR || ! InstallMemory::ranOut($error['message'])) {
                return;
            }

            ini_set('memory_limit', (string) (memory_get_usage(true) + self::ROOM_FOR_CLOSING_WORDS));
            $advice = self::$advice === '' ? $error['message'] : self::$advice;
            self::$advice = null;
            register_shutdown_function(static function () use ($advice): void {
                fwrite(STDERR, PHP_EOL . $advice . PHP_EOL);
            });
        });
    }

    public static function disarm(): void
    {
        self::$advice = null;
        HandleExceptions::$reservedMemory = null;
    }
}
