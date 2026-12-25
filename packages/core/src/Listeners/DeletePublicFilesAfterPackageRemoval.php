<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Actions\DeletePublicFilesOfRemovedPackagesAction;
use Illuminate\Console\Events\CommandFinished;
use Throwable;

/**
 * `composer remove` ends with `artisan package:discover`, which is the first moment Capell runs without the package.
 * `capell:package-cache` covers a deployment that ran Composer somewhere else.
 */
final readonly class DeletePublicFilesAfterPackageRemoval
{
    public function handle(CommandFinished $event): void
    {
        if (! in_array($event->command, ['package:discover', 'capell:package-cache'], true) || $event->exitCode !== 0) {
            return;
        }

        // A failure is said here and logged; it does not stop the rest of a Composer run.
        try {
            DeletePublicFilesOfRemovedPackagesAction::run();
        } catch (Throwable $throwable) {
            report($throwable);
            $event->output->writeln('<error>' . $throwable->getMessage() . '</error>');
        }
    }
}
