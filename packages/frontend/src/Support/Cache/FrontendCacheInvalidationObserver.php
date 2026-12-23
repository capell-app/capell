<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;

final class FrontendCacheInvalidationObserver implements ShouldHandleEventsAfterCommit
{
    /**
     * Also for a record that a saved one belongs to. Nothing may have changed on
     * it, and that says nothing of its dates.
     */
    public function saved(Model $model): void
    {
        resolve(RenderedModelChangeLog::class)->withoutReachedDates(
            static fn () => resolve(CacheInvalidationRegistry::class)->invalidateChangedModel($model),
        );
    }

    public function deleted(Model $model): void
    {
        $this->saved($model);
    }

    public function restored(Model $model): void
    {
        $this->saved($model);
    }
}
