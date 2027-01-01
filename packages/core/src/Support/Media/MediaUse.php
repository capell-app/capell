<?php

declare(strict_types=1);

namespace Capell\Core\Support\Media;

use Capell\Core\Contracts\Media\KeepsMediaInTrash;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Media;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\Site;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\Properties\PropertyMediaUsage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;

/**
 * The one rule for whether a media file is in use, on any site and whoever asks.
 *
 * A file is in use when content is attached to it, when a page or term property holds it, when a package records that
 * it shows it, or when the record it was added to still exists, in the bin or not. A file a site only keeps in its library is not in use by that. When the
 * kind of record is not known here, or cannot be read, the file counts as in use, so it is kept. An address pasted into
 * text is found by {@see MediaLinkedInText}, which has to read the text and so is asked separately.
 *
 * @internal
 */
final class MediaUse
{
    /** The collections in which a site keeps library files, rather than its own logo or image. */
    public const array LIBRARY_COLLECTIONS = ['uploads', MediaCollectionEnum::Video->value];

    public static function isUsed(Media $media): bool
    {
        return self::whereUsed($media->newQueryWithoutScopes()->useWritePdo()->whereKey($media->getKey()))->exists();
    }

    /**
     * Whether a file in the trash is still needed there: something points at it, a package may bring it back, or the
     * record it belongs to is in the bin and was put there first, so bringing that record back brings the file back.
     */
    public static function isNeededInTrash(Media $media): bool
    {
        $query = $media->newQueryWithoutScopes()->whereKey($media->getKey());
        $pointsAtFile = $query->where(function (Builder $used) use ($query): void {
            foreach (self::references($query) as $reference) {
                $used->orWhereExists($reference);
            }
        });

        if ($pointsAtFile->exists()) {
            return true;
        }

        foreach (app()->tagged(KeepsMediaInTrash::TAG) as $keeper) {
            if ($keeper instanceof KeepsMediaInTrash && $keeper->needsInTrash($media)) {
                return true;
            }
        }

        return self::ownerWaitsInBin($media);
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function whereUsed(Builder $query): Builder
    {
        $uses = self::uses($query);

        return $query->where(function (Builder $used) use ($uses): void {
            foreach ($uses as $use) {
                $used->orWhereExists($use);
            }
        });
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function whereUnused(Builder $query): Builder
    {
        foreach (self::uses($query) as $use) {
            $query->whereNotExists($use);
        }

        return $query;
    }

    /**
     * Adds `is_used` to each file of a listing, so a page of files does not ask one by one.
     *
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function selectIsUsed(Builder $query): Builder
    {
        $uses = self::uses($query);

        new SqlFragment(
            sprintf(
                '(CASE WHEN %s THEN 1 ELSE 0 END) as %s',
                implode(' OR ', array_map(static fn (QueryBuilder $use): string => 'EXISTS (' . $use->toSql() . ')', $uses)),
                $query->getQuery()->getGrammar()->wrap('is_used'),
            ),
            array_values(array_merge(...array_map(static fn (QueryBuilder $use): array => $use->getBindings(), $uses))),
        )->applySelect($query->getQuery());

        return $query;
    }

    /**
     * Correlated rows, one or none, for the outer file when its own record uses it. The file is aliased `owned_media`.
     *
     * @param  Builder<Media>  $mediaQuery
     */
    public static function ownerRow(Builder $mediaQuery): QueryBuilder
    {
        $media = $mediaQuery->getModel();
        $owned = $media->getConnection()->query()
            ->from($media->getTable(), 'owned_media')
            ->whereColumn('owned_media.' . $media->getKeyName(), $mediaQuery->qualifyColumn($media->getKeyName()))
            ->whereNotNull('owned_media.model_id')
            ->whereNot(fn (QueryBuilder $library): QueryBuilder => $library
                ->whereIn('owned_media.model_type', self::morphTypes(new Site))
                ->whereIn('owned_media.collection_name', self::LIBRARY_COLLECTIONS));

        // A page that no longer exists uses nothing. A page in the trash still holds its photos.
        foreach (CapellCore::getPageVariationModels() as $class) {
            $model = new $class;

            // Without its table nothing says the page is gone, so its files count as in use.
            if (! resolve(RuntimeSchemaState::class)->hasTable($model->getTable())) {
                continue;
            }

            $owned->where(fn (QueryBuilder $query): QueryBuilder => $query
                ->whereNotIn('owned_media.model_type', self::morphTypes($model))
                ->orWhereExists($model->getConnection()->query()
                    ->selectRaw('1')
                    ->from($model->getTable())
                    ->whereColumn($model->getQualifiedKeyName(), 'owned_media.model_id')));
        }

        return $owned;
    }

    /**
     * Matches a text column that holds the keys of any model with a model's own key.
     *
     * PostgreSQL refuses to compare the two, and the others then read every row. Turning the key into text, not the
     * column into a number, keeps the column's index in use. PostgreSQL needs VARCHAR for that, not TEXT. MySQL must
     * not use a cast: it brings the connection's collation with it, which can clash with the column's.
     */
    public static function whereTextKey(QueryBuilder $query, Model $model, string $textColumn, string $keyColumn): QueryBuilder
    {
        $platform = CapellDatabase::for($model);
        $grammar = $query->getGrammar();
        $key = $grammar->wrap($keyColumn);
        $keyAsText = $platform->family() === DatabaseFamily::PostgreSql
            ? SqlFragment::raw(sprintf('CAST(%s AS VARCHAR)', $key))
            : $platform->queryDialect()->concatenate(SqlFragment::raw($key), SqlFragment::raw("''"));

        new SqlFragment($grammar->wrap($textColumn) . ' = ' . $keyAsText->sql, $keyAsText->bindings)->applyWhere($query);

        return $query;
    }

    /**
     * Whether the records files of this kind belong to can be read: their package is there, and so is their table.
     * Asked first, because a failed query would end a transaction it runs in on PostgreSQL.
     */
    public static function canReadOwners(string $type): bool
    {
        return once(static function () use ($type): bool {
            $class = Relation::getMorphedModel($type) ?? $type;

            if (! is_a($class, Model::class, true)) {
                return false;
            }

            $owner = new $class;

            try {
                return $owner->getConnection()->getSchemaBuilder()->hasTable($owner->getTable());
            } catch (QueryException) {
                return false;
            }
        });
    }

    /** @return list<string> */
    public static function morphTypes(Model $model): array
    {
        return array_values(array_unique([$model->getMorphClass(), $model::class]));
    }

    /**
     * @param  Builder<Media>  $query
     * @return list<QueryBuilder>
     */
    private static function uses(Builder $query): array
    {
        return [...self::references($query), self::recordedByPackage($query), self::ownerRow($query)->selectRaw('1')];
    }

    /**
     * A package records the files its own records show, such as a picture placed in a widget, in the content graph.
     * The graph can lag behind the content, so it decides what may not be deleted, not what may leave the trash.
     *
     * @param  Builder<Media>  $query
     */
    private static function recordedByPackage(Builder $query): QueryBuilder
    {
        $media = $query->getModel();
        $edges = new ContentGraphEdge;

        return $edges->newQueryWithoutScopes()->toBase()
            ->selectRaw('1')
            ->whereIn($edges->qualifyColumn('target_type'), self::morphTypes($media))
            ->whereColumn($edges->qualifyColumn('target_id'), $query->qualifyColumn($media->getKeyName()));
    }

    /**
     * @param  Builder<Media>  $query
     * @return list<QueryBuilder>
     */
    private static function references(Builder $query): array
    {
        $media = $query->getModel();
        $mediaKey = $query->qualifyColumn($media->getKeyName());
        $attachments = new AssetAttachment;
        $references = [self::whereTextKey(
            $attachments->newQueryWithoutScopes()->toBase()
                ->selectRaw('1')
                // One type name, as the attachment relation reads it: with two, MySQL reads every attachment.
                ->where($attachments->qualifyColumn('asset_type'), $media->getMorphClass()),
            $attachments,
            $attachments->qualifyColumn('asset_id'),
            $mediaKey,
        )];

        return [...$references, ...PropertyMediaUsage::correlatedExistence(
            $query,
            PagePropertyValue::query()->withoutGlobalScopes(),
            TermPropertyValue::query()->withoutGlobalScopes(),
        )];
    }

    private static function ownerWaitsInBin(Media $media): bool
    {
        $type = $media->model_type;

        if ($type === null || $media->model_id === null) {
            return false;
        }

        // The package that owned the file may be switched off for now, so there is nothing to ask.
        if (! self::canReadOwners($type)) {
            return true;
        }

        $class = Relation::getMorphedModel($type) ?? $type;
        /** @var Model $owner */
        $owner = new $class;

        if (($owner instanceof Site && in_array($media->collection_name, self::LIBRARY_COLLECTIONS, true))
            || ! in_array(SoftDeletes::class, class_uses_recursive($owner), true)) {
            return false;
        }

        $deletedAt = $owner->newQueryWithoutScopes()->whereKey($media->model_id)->first()?->getAttribute('deleted_at');

        return $deletedAt !== null && $media->deleted_at?->greaterThanOrEqualTo($deletedAt) === true;
    }
}
