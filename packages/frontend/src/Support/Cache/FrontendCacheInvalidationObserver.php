<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Support\Cache\AfterSave;
use Illuminate\Database\Eloquent\Model;

/**
 * Clears what shows a saved record. A save touches a page, its translations and its addresses, and each of
 * them points to the same stored copies, so they are cleared together, once, after the save.
 */
final class FrontendCacheInvalidationObserver
{
    /**
     * Also for a record that a saved one belongs to. Nothing may have changed on
     * it, and that says nothing of its dates.
     */
    public function saved(Model $model): void
    {
        $record = $model::class . ':' . $model->getKey();

        // What the save replaced is remembered per object, so each object that has some is kept.
        if (resolve(PreChangeInvalidationSnapshots::class)->has($model)) {
            $record .= ':' . spl_object_id($model);
        }

        resolve(AfterSave::class)->collect('frontend.changed-models', [$record => $model], static function (array $models): void {
            resolve(RenderedModelChangeLog::class)->withoutReachedDates(
                static fn () => resolve(ChangedModelsClearing::class)->clear(array_values($models), resolve(CacheInvalidationRegistry::class)),
            );
        });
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
