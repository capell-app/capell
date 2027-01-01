<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\Site;
use Capell\Core\Models\Term;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Support\Content\RecordTypeName;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Throwable;

final class BuildMediaUsageItemsAction
{
    use AsFake;
    use AsObject;

    public const int DEFAULT_LIMIT = 12;

    /**
     * @return list<array{label: string, type: string, title: string, url: string|null}>
     */
    public function handle(?Media $media, bool $showAll = false): array
    {
        if (! $media instanceof Media) {
            return [];
        }

        $items = [];
        $owner = $media->model;

        // A site only keeps a file in its library; that is not a place the file is used.
        $isLibraryFile = $owner instanceof Site && in_array($media->collection_name, MediaUse::LIBRARY_COLLECTIONS, true);

        if ($owner instanceof Model && ! $isLibraryFile) {
            $items[] = $this->usageItem(
                label: (string) __('capell-admin::media.attached_to'),
                model: $owner,
            );
        }

        $query = SiteAccess::current()->scopeAssetAttachments($media->assetRelations()->getQuery())
            ->with('related')
            ->orderBy('order')
            ->orderBy('id');

        $relations = ($showAll ? $query : $query->limit(self::DEFAULT_LIMIT))->get();

        foreach ($relations as $relation) {
            if (! $relation instanceof AssetAttachment) {
                continue;
            }

            $related = $relation->related;

            if (! $related instanceof Model) {
                continue;
            }

            $items[] = $this->usageItem(
                label: (string) __('capell-admin::media.used_on'),
                model: $related,
            );
        }

        $remaining = $showAll ? null : max(0, self::DEFAULT_LIMIT - $relations->count());

        foreach ($this->propertyOwners($media, $remaining) as $propertyOwner) {
            $items[] = $this->usageItem(
                label: (string) __('capell-admin::media.used_in_property'),
                model: $propertyOwner,
            );
        }

        return $items;
    }

    /**
     * Pages (trashed included), then terms, the actor can see whose property values point at the media item.
     *
     * @return list<Page|Term>
     */
    private function propertyOwners(Media $media, ?int $limit): array
    {
        if ($limit === 0) {
            return [];
        }

        $access = SiteAccess::current();
        // Trashed pages still hold their values and count as uses, so they are listed too.
        $pages = $access->query(Page::class)
            ->withTrashed()
            ->whereIn('id', $access->query(PagePropertyValue::class)->where('media_id', $media->getKey())->select('page_id'))
            ->orderBy('id')
            ->when($limit !== null, fn (Builder $query): Builder => $query->limit((int) $limit))
            ->get()
            ->all();

        $remaining = $limit === null ? null : $limit - count($pages);

        if ($remaining === 0) {
            return array_values($pages);
        }

        $terms = $access->query(Term::class)
            ->whereIn('id', $access->query(TermPropertyValue::class)->where('media_id', $media->getKey())->select('term_id'))
            ->orderBy('id')
            ->when($remaining !== null, fn (Builder $query): Builder => $query->limit((int) $remaining))
            ->get()
            ->all();

        return [...array_values($pages), ...array_values($terms)];
    }

    /**
     * @return array{label: string, type: string, title: string, url: string|null}
     */
    private function usageItem(string $label, Model $model): array
    {
        return [
            'label' => $label,
            'type' => RecordTypeName::one($model),
            'title' => MediaUseFinder::placeName($this->modelTitle($model), $model),
            'url' => $this->resourceUrl($model),
        ];
    }

    private function modelTitle(Model $model): string
    {
        // Not everything that uses a picture has a name: an address does not.
        $name = $model->hasAttribute('name') ? $model->getAttribute('name') : null;

        if (filled($name)) {
            return (string) $name;
        }

        return sprintf('%s #%s', RecordTypeName::one($model), $model->getKey());
    }

    private function resourceUrl(Model $model): ?string
    {
        $modelType = class_basename($model);
        $resource = AdminSurfaceLookup::resourceIfRegistered($modelType);

        if ($resource === null && $model instanceof Pageable) {
            $resource = AdminSurfaceLookup::resourceIfRegistered('Page', Str::lower($modelType));
        }

        if ($resource === null || ! $this->canEditResourceRecord($resource, $model)) {
            return null;
        }

        try {
            return $resource::getUrl('edit', ['record' => $model->getKey()]);
        } catch (RouteNotFoundException) {
            return null;
        }
    }

    /**
     * @param  class-string<resource>  $resource
     */
    private function canEditResourceRecord(string $resource, Model $model): bool
    {
        try {
            return $resource::hasPage('edit') && $resource::canEdit($model);
        } catch (Throwable) {
            return false;
        }
    }
}
