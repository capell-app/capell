<?php

declare(strict_types=1);

namespace Capell\Core\Support\Process;

use Illuminate\Console\Application;
use Illuminate\Foundation\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use ReflectionProperty;

/** Asks whether a command is there without making every command, as Artisan::all() does: that loads the whole admin panel. */
final class KnownArtisanCommands
{
    public static function has(string $name): bool
    {
        $kernel = Artisan::getFacadeRoot();
        $application = $kernel instanceof Kernel ? new ReflectionProperty(Kernel::class, 'artisan')->getValue($kernel) : null;

        return $application instanceof Application
            ? $application->has($name)
            : array_key_exists($name, Artisan::all());
    }
}
