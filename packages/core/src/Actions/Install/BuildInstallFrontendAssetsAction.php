<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Actions\RunNpmBuildAction;
use Capell\Core\Contracts\ProgressReporter;
use Capell\Core\Support\Process\KnownArtisanCommands;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildInstallFrontendAssetsAction
{
    use AsFake;
    use AsObject;

    public function handle(?ProgressReporter $reporter = null, bool $frontendExpected = false, bool $errorPages = true): void
    {
        // Frontend owns package-manager detection, dependencies and Vite integration.
        if ($frontendExpected || KnownArtisanCommands::has('capell:frontend-after-install')) {
            RunArtisanCommandAction::run('capell:frontend-after-install', ['--apply' => true, '--no-interaction' => true, ...($errorPages ? [] : ['--without-error-pages' => true])], $reporter);

            return;
        }

        RunNpmBuildAction::run();
    }
}
