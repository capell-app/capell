<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Publishing\SchedulesPublication;
use Capell\Core\Data\PublicModelWithdrawalData;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Contracts\Statusable;
use Capell\Core\Models\Site;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Listens to every model, because any record can be shown on a page. The work
 * waits for the commit: a visit in between still reads the old state, and what
 * it stores must count as older than the change.
 *
 * @internal
 */
final class RenderedModelChangeObserver
{
    /** @param array<int, mixed> $payload */
    public static function changed(string $eventName, array $payload): void
    {
        $model = $payload[0] ?? null;

        if (! $model instanceof Model) {
            return;
        }

        $mayHaveReturned = self::mayHaveReturned($model);

        DB::afterCommit(static function () use ($model, $mayHaveReturned): void {
            resolve(RenderedModelChangeLog::class)->record($model, $mayHaveReturned);
        });
    }

    /**
     * A page stored while the record was deleted never loaded it, so nothing
     * says which stored pages it belongs on: its site's stored pages are cleared.
     *
     * @param  array<int, mixed>  $payload
     */
    public static function restored(string $eventName, array $payload): void
    {
        $model = $payload[0] ?? null;

        if (! $model instanceof Model || self::isDraft($model)) {
            return;
        }

        DB::afterCommit(static function () use ($model): void {
            resolve(RenderedModelChangeLog::class)->record($model, mayHaveReturned: true);

            if ($model instanceof Publishable && self::isPublic($model)) {
                event(new FrontendSurrogateKeysInvalidated(self::siteKeys($model)));
            }
        });
    }

    /**
     * A record passed to the cache registry with nothing changed on it has
     * reached a date. Stored pages name it, so exactly those are withdrawn.
     * Pages and models on Core's own schedule announce this themselves.
     */
    public static function reachedDate(Model $model): bool
    {
        if (! $model instanceof Publishable || ! $model->exists || $model->wasRecentlyCreated || $model->getChanges() !== []) {
            return false;
        }

        if ($model->getAttribute('visible_from') !== null) {
            return true;
        }

        return $model->getAttribute('visible_until') !== null;
    }

    public static function announceReachedDate(Model $model): void
    {
        if ($model instanceof Pageable || $model instanceof SchedulesPublication || self::isDraft($model)) {
            return;
        }

        try {
            $announcement = new FrontendSurrogateKeysInvalidated([], PublicModelWithdrawalData::forModel($model));
        } catch (ClassMorphViolationException|InvalidArgumentException) {
            // Nothing can name this record's stored pages: it has no morph alias, or no whole-number key.
            $announcement = new FrontendSurrogateKeysInvalidated(self::siteKeys($model));
        }

        event($announcement);
    }

    private static function mayHaveReturned(Model $model): bool
    {
        $changed = $model->wasChanged(['visible_from', 'visible_until', 'deleted_at'])
            || ($model instanceof Statusable && $model->wasChanged('status'));

        return $changed
            && ! self::isDraft($model)
            && (! $model instanceof Publishable || self::isPublic($model));
    }

    private static function isPublic(Publishable $model): bool
    {
        return $model->publishVisibilityState() === PublishVisibilityStateEnum::published;
    }

    /** A draft lives in its own row until it is published, and no public page shows it. */
    private static function isDraft(Model $model): bool
    {
        $workspaceId = $model->getAttributes()['workspace_id'] ?? 0;

        return is_numeric($workspaceId) && (int) $workspaceId > 0;
    }

    /** @return list<string> */
    private static function siteKeys(Model $model): array
    {
        $siteId = $model->getAttributes()['site_id'] ?? null;
        $siteIds = is_numeric($siteId) ? [(int) $siteId] : Site::query()->pluck('id')->all();

        return array_map(static fn (mixed $id): string => 'site-' . (is_numeric($id) ? (int) $id : 0), array_values($siteIds));
    }
}
