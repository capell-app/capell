<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Models\Site;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Makes every stored public page render again after a change that can show on any of them, such as a
 * package setting or a new asset build. Pages stay reachable: nothing is withdrawn, only refreshed.
 */
final class RefreshStoredPublicPagesAction
{
    use AsFake;
    use AsObject;

    public function handle(): void
    {
        resolve(CapellCacheManager::class)->flushCache();

        // Bound by the optional package that stores whole pages.
        if (app()->bound(FrontendOutputCacheInvalidator::class)) {
            resolve(FrontendOutputCacheInvalidator::class)->invalidateAll();
        }

        // Fragments and the CDN go last, so an edge refill finds the refreshed origin.
        InvalidateFrontendSurrogateKeysAction::run(
            Site::query()->toBase()->pluck('id')->map(static fn (mixed $id): string => 'site-' . (is_scalar($id) ? (string) $id : ''))->values()->all(),
        );
    }
}
