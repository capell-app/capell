<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The use a file has through the record it was added to: a photo put on a page belongs to that page, so the page
 * uses it although nothing else points at it. Files a site only keeps in its library are not in use by that.
 */
final class MediaOwnerUsage
{
    /**
     * One or nothing: whether the file's own record uses it and no other tracked use already names that record.
     */
    public static function count(Media $media): int
    {
        $query = $media->newQuery()->withoutGlobalScopes()->whereKey($media->getKey());

        return $query->whereExists(self::subquery($query)->selectRaw('1'))->exists() ? 1 : 0;
    }

    /**
     * Correlated subquery for a media listing. It finds one row when the outer file's own record uses it.
     *
     * @param  Builder<Media>  $mediaQuery
     */
    public static function subquery(Builder $mediaQuery): QueryBuilder
    {
        $media = $mediaQuery->getModel();
        $site = new Site;
        $attachments = new AssetAttachment;
        $propertyValues = new PagePropertyValue;
        $page = new Page;

        $owned = $media->getConnection()->query()
            ->from($media->getTable(), 'owned_media')
            ->whereColumn('owned_media.' . $media->getKeyName(), $mediaQuery->qualifyColumn($media->getKeyName()))
            ->whereNotNull('owned_media.model_id')
            ->whereNot(fn (QueryBuilder $library): QueryBuilder => $library
                ->whereIn('owned_media.model_type', self::morphTypes($site))
                ->whereIn('owned_media.collection_name', ['uploads', MediaCollectionEnum::Video->value]))
            ->whereNotExists(SiteAccess::current()->query(AssetAttachment::class)
                ->selectRaw('1')
                ->where($attachments->qualifyColumn('asset_type'), $media->getMorphClass())
                ->whereColumn($attachments->qualifyColumn('asset_id'), 'owned_media.' . $media->getKeyName())
                ->whereColumn($attachments->qualifyColumn('related_type'), 'owned_media.model_type')
                ->whereColumn($attachments->qualifyColumn('related_id'), 'owned_media.model_id')
                ->toBase())
            ->where(fn (QueryBuilder $query): QueryBuilder => $query
                ->whereNotIn('owned_media.model_type', self::morphTypes($page))
                ->orWhereNotExists(SiteAccess::current()->query(PagePropertyValue::class)
                    ->selectRaw('1')
                    ->whereColumn($propertyValues->qualifyColumn('media_id'), 'owned_media.' . $media->getKeyName())
                    ->whereColumn($propertyValues->qualifyColumn('page_id'), 'owned_media.model_id')
                    ->toBase()));

        // A page that no longer exists uses nothing. A page in Recently deleted still holds its photos.
        foreach (CapellCore::getPageVariationModels() as $class) {
            $model = new $class;

            $owned->where(fn (QueryBuilder $query): QueryBuilder => $query
                ->whereNotIn('owned_media.model_type', self::morphTypes($model))
                ->orWhereExists($model->getConnection()->query()
                    ->selectRaw('1')
                    ->from($model->getTable())
                    ->whereColumn($model->getQualifiedKeyName(), 'owned_media.model_id')));
        }

        return $owned;
    }

    /** @return list<string> */
    private static function morphTypes(Model $model): array
    {
        return array_values(array_unique([$model->getMorphClass(), $model::class]));
    }
}
