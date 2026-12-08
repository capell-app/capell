<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

/**
 * Laravel's `/up` route answers 500 when a listener of its DiagnosingHealth event throws. In production
 * a package cache that no longer matches the installed Composer packages is served as-is,
 * so uptime monitors on `/up` must see it. Outside production the boot rediscovers instead.
 */
final readonly class FailHealthRouteWhenPackageCacheIsStale
{
    public function __construct(private Application $app) {}

    public function handle(): void
    {
        if (! $this->app->environment('production')) {
            return;
        }

        $freshness = $this->app->make(PackageCacheFreshness::class);
        $state = $freshness->state();

        throw_if(
            $state->isOutOfDate(),
            RuntimeException::class,
            $freshness->describe($state) . ' ' . PackageCacheFreshness::REMEDIATION,
        );
    }
}
