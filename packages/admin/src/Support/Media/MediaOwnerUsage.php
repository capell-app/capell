<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Adds the record a file belongs to, a page for a photo put on that page, to the number of places that use the file.
 * Whether a file is in use at all is {@see MediaUse}; this only avoids counting the same record twice.
 */
final class MediaOwnerUsage
{
    /** One or nothing: whether the file's own record uses it and no other counted use already names that record. */
    public static function count(Media $media): int
    {
        $query = SiteAccess::current()->query(Media::class)->withTrashed()->whereKey($media->getKey());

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
        $attachments = new AssetAttachment;
        $propertyValues = new PagePropertyValue;

        $attached = SiteAccess::current()->query(AssetAttachment::class)
            ->selectRaw('1')
            ->where($attachments->qualifyColumn('asset_type'), $media->getMorphClass())
            ->whereColumn($attachments->qualifyColumn('related_type'), 'owned_media.model_type')
            ->toBase();
        MediaUse::whereTextKey($attached, $attachments, $attachments->qualifyColumn('asset_id'), 'owned_media.' . $media->getKeyName());
        MediaUse::whereTextKey($attached, $attachments, $attachments->qualifyColumn('related_id'), 'owned_media.model_id');

        return MediaUse::ownerRow($mediaQuery)
            ->whereNotExists($attached)
            ->where(fn (QueryBuilder $query): QueryBuilder => $query
                ->whereNotIn('owned_media.model_type', MediaUse::morphTypes(new Page))
                ->orWhereNotExists(SiteAccess::current()->query(PagePropertyValue::class)
                    ->selectRaw('1')
                    ->whereColumn($propertyValues->qualifyColumn('media_id'), 'owned_media.' . $media->getKeyName())
                    ->whereColumn($propertyValues->qualifyColumn('page_id'), 'owned_media.model_id')
                    ->toBase()));
    }
}
