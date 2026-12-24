<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Cache;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Contracts\Publishing\SchedulesPublication;
use Capell\Core\Data\PublicModelWithdrawalData;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\BlueprintPropertySet;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Contracts\Statusable;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\PropertySet;
use Capell\Core\Models\Site;
use Capell\Core\Models\Taxonomy;
use Capell\Core\Models\Term;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Support\Cache\AfterSave;
use Capell\Core\Support\Cache\AfterSaveStep;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Listens to every model, because a package's own can be shown on a page: one
 * it registers with `CapellCore::registerModels()`, or that has publish dates
 * or a status. The work waits for the commit: a visit in between still reads the old state, and what
 * it stores must count as older than the change.
 *
 * @internal
 */
final class RenderedModelChangeObserver
{
    /** Core's models behind the property fields on pages, which it does not register. */
    private const array PROPERTY_MODELS = [
        BlueprintPropertySet::class, PagePropertyValue::class, PropertyDefinition::class,
        PropertySet::class, Taxonomy::class, Term::class, TermPropertyValue::class,
    ];

    /** @param array<int, mixed> $payload */
    public static function changed(string $eventName, array $payload): void
    {
        $model = $payload[0] ?? null;

        if (! $model instanceof Model || ! self::canBeOnAPage($model)) {
            return;
        }

        $mayHaveReturned = self::mayHaveReturned($model);

        $afterSave = resolve(AfterSave::class);

        if (CacheInvalidationDependencyRegistry::isNavigation($model::class)) {
            // Its package clears a menu under some of its keys, but not the ones it is kept under for each language.
            $afterSave->once(
                'frontend.menus:' . $model::class,
                static fn () => resolve(CacheInvalidationRegistry::class)->invalidateForModel($model::class),
                AfterSaveStep::Mark,
            );
        }

        $record = $model::class . ':' . $model->getKey();
        $afterSave->collect('frontend.changes', [$record => $model], static function (array $models): void {
            resolve(RenderedModelChangeLog::class)->recordMany(array_values($models));
        }, AfterSaveStep::Mark);

        if ($mayHaveReturned) {
            $afterSave->once('frontend.returned:' . $record, static function () use ($model): void {
                resolve(RenderedModelChangeLog::class)->record($model, mayHaveReturned: true);
            }, AfterSaveStep::Mark);
        }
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

        if (! $model instanceof Publishable || ! $model instanceof Model || self::isDraft($model) || ! self::isPublic($model)) {
            return;
        }

        DB::afterCommit(static function () use ($model): void {
            event(new FrontendSurrogateKeysInvalidated(self::siteKeys($model)));
        });
    }

    /**
     * A record a scheduled clear passes to the cache registry has nothing
     * changed on it: it has reached a date. Stored pages name it, so exactly
     * those are withdrawn. Pages and models on Core's own schedule announce this
     * themselves, and no public page shows a draft.
     */
    public static function reachedDate(Model $model): bool
    {
        if (! $model instanceof Publishable || ! $model->exists || $model->wasRecentlyCreated
            || $model->getChanges() !== [] || self::isDraft($model)) {
            return false;
        }

        if ($model->getAttribute('visible_from') !== null) {
            return true;
        }

        return $model->getAttribute('visible_until') !== null;
    }

    public static function announceReachedDate(Model $model): void
    {
        if ($model instanceof Pageable || $model instanceof SchedulesPublication) {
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

    /**
     * Known from the class alone, so a save of any other record of the
     * application costs nothing: no read, no write and no lock.
     */
    private static function canBeOnAPage(Model $model): bool
    {
        if ($model instanceof Publishable || $model instanceof Statusable) {
            return true;
        }

        return array_any([...array_values(CapellCore::getModels()), ...self::PROPERTY_MODELS], fn ($registered): bool => $model instanceof $registered);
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
