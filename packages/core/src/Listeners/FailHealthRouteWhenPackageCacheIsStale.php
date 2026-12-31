<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Enums\PackageCacheState;
use Capell\Core\Support\PackageRegistry\PackageCacheFreshness;
use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

/**
 * Laravel's `/up` route answers 500 when a listener of its DiagnosingHealth event throws. In production
 * a package cache that no longer matches the installed Composer packages is served as-is,
 * so uptime monitors on `/up` must see it. Outside production the boot rediscovers instead.
 * While Capell removes a package itself the difference is expected, and it lasts until the cache is built again.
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

        if (in_array($state, [PackageCacheState::Stale, PackageCacheState::Incomplete], true) && $freshness->isRebuildExpected()) {
            return;
        }

        throw_if($state === PackageCacheState::Incomplete, $freshness->leftOutException());

        throw_if(
            $state->isOutOfDate(),
            RuntimeException::class,
            $freshness->describe($state) . ' ' . __('capell-core::doctor.package_cache.remediation'),
        );
    }
}
