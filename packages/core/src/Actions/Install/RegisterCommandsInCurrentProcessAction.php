<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Support\Process\KnownArtisanCommands;
use Illuminate\Support\Facades\Artisan;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\Console\Command\Command;

final class RegisterCommandsInCurrentProcessAction
{
    use AsFake;
    use AsObject;

    /** @param iterable<class-string<Command>|Command> $commands */
    public function handle(iterable $commands): void
    {
        foreach ($commands as $command) {
            $instance = is_string($command) ? app()->make($command) : $command;
            $name = $instance->getName();

            if ($name !== null && KnownArtisanCommands::has($name)) {
                continue;
            }

            Artisan::registerCommand($instance);
        }
    }
}
