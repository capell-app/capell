<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Actions\BuildPackageCacheAction;
use Capell\Core\Actions\ClearStaleFilamentComponentCacheAction;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Composer runs `artisan package:discover` after every install, update and require. Rebuilding the Capell
 * manifest cache there keeps it in step with the installed packages, so a newly required package is
 * registered without a separate `capell:package-cache` step. It also drops a Filament panel component cache
 * that still names a class from a removed package, which would otherwise fail every admin request.
 * A failed rebuild leaves a marker beside the cache, so Doctor, Site Health and `/up` report it
 * instead of the failure staying in the log.
 */
final readonly class RebuildPackageCacheAfterPackageDiscovery
{
    public function __construct(private Application $app) {}

    public function handle(CommandFinished $event): void
    {
        if ($event->command !== 'package:discover' || $event->exitCode !== 0) {
            return;
        }

        // Composer runs this from its post-autoload-dump script; a failure here must be reported, not
        // fail the whole `composer install`.
        try {
            ClearStaleFilamentComponentCacheAction::run();
        } catch (Throwable $throwable) {
            report($throwable);
        }

        // Without a cache an application works out the packages per request, so there is nothing stale to replace.
        // In production a web request may not do that: a missing cache takes the site down until it is built.
        if (! $this->app->environment('production')
            && ! file_exists($this->app->bootstrapPath('cache/capell-package-manifests.php'))) {
            return;
        }

        try {
            BuildPackageCacheAction::run();
        } catch (Throwable $throwable) {
            resolve(PackageCacheFreshness::class)->recordRebuildFailure($throwable);
            report($throwable);
        }
    }
}
