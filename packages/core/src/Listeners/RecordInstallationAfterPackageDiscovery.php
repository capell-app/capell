<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Support\Install\ApplicationInstallation;
use Illuminate\Console\Events\CommandFinished;
use Throwable;

/** Composer runs `artisan package:discover` after every install, update and require. */
final readonly class RecordInstallationAfterPackageDiscovery
{
    public function __construct(private ApplicationInstallation $installation) {}

    public function handle(CommandFinished $event): void
    {
        if ($event->command !== 'package:discover' || $event->exitCode !== 0) {
            return;
        }

        // A failure here must be reported, not fail the whole `composer install`.
        try {
            $this->installation->checkFiles();
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
