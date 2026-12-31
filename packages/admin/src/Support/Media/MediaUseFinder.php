<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Admin\Data\Media\MediaUseData;
use Capell\Admin\Data\Media\MediaUsePlaceData;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\Site;
use Capell\Core\Models\Term;
use Capell\Core\Models\TermPropertyValue;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Content\RecordTypeName;
use Capell\Core\Support\Media\MediaLinkedInText;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\Media\StoredText;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\TableName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Throwable;

/**
 * Finds the places that use a file, for the screens that list them and for the check before a delete.
 *
 * Reading the stored text is the costly part, so it is read once for all files and the answer is kept for the request. A delete always asks again ({@see self::fresh()}).
 */
final class MediaUseFinder
{
    private bool $primed = false;

    /** @var array<int, MediaUseData> */
    private array $found = [];

    /** @var array<int, array<string, list<int|string|null>>> */
    private array $links = [];

    /** @var array<int, bool> whether the text could be read for a file */
    private array $read = [];

    /** The files a list could show, read together: the text is then read once a request, not once a file. */
    public function primeAll(): void
    {
        if (! $this->primed) {
            $this->primed = true;
            $this->prime(Media::query()->withoutGlobalScopes()->get());
        }
    }

    /** @return list<int> the files that stored text links to, and every file when the text cannot be read */
    public function linkedKeys(): array
    {
        $this->primeAll();

        return array_keys(array_filter($this->read, fn (bool $read, int $key): bool => ! $read || $this->links[$key] !== [], ARRAY_FILTER_USE_BOTH));
    }

    public function for(Media $media): MediaUseData
    {
        $this->primeAll();

        return $this->found[(int) $media->getKey()] ??= $this->find($media);
    }

    public function fresh(Media $media): MediaUseData
    {
        $key = (int) $media->getKey();
        unset($this->found[$key], $this->read[$key], $this->links[$key]);

        return $this->found[$key] = $this->find($media);
    }

    /** @param iterable<Media> $media */
    private function prime(iterable $media): void
    {
        $unread = [];

        foreach ($media as $file) {
            if (! array_key_exists((int) $file->getKey(), $this->read)) {
                $unread[(int) $file->getKey()] = $file;
            }
        }

        if ($unread === []) {
            return;
        }

        $unreadable = null;
        $links = MediaLinkedInText::linksTo(array_values($unread), $unreadable);

        foreach (array_keys($unread) as $key) {
            $this->links[$key] = $links[$key] ?? [];
            $this->read[$key] = $unreadable === null;
        }
    }

    private function find(Media $media): MediaUseData
    {
        $this->prime([$media]);

        $key = (int) $media->getKey();
        $certain = $this->read[$key];
        $access = SiteAccess::current();
        $places = [];
        $hidden = [];
        $onlyPages = true;

        foreach ($this->holders($media) as $id => $holder) {
            if (! $holder instanceof Model) {
                $hidden[$id] = true;
                $onlyPages = false;

                continue;
            }

            $onlyPages = $onlyPages && $holder instanceof Pageable;

            if ($access->canUseRecord($holder)) {
                $places[$id] = new MediaUsePlaceData($id, $this->title($holder), $this->url($holder));
            } else {
                $hidden[$id] = true;
            }
        }

        // The rule says it is in use and no record says where, or its own record cannot be read.
        if ($places === [] && $hidden === [] && MediaUse::isUsed($media)) {
            $hidden['unnamed'] = true;
            $onlyPages = false;
        }

        if ($media->model_type !== null && ! MediaUse::canReadOwners($media->model_type)) {
            $certain = false;
        }

        return new MediaUseData(array_values($places), count($hidden), $certain, $onlyPages);
    }

    /**
     * Each record that uses the file, once. Null stands for a place that no record can be shown for.
     *
     * @return array<string, Model|null>
     */
    private function holders(Media $media): array
    {
        $holders = [];
        $add = function (?string $type, int|string|null $id) use (&$holders): void {
            if ($type === null || $id === null) {
                return;
            }

            $record = $this->record($type, $id);

            // A translation is part of what it translates.
            if ($record instanceof Translation) {
                $type = (string) $record->translatable_type;
                $id = $record->translatable_id;
                $record = $this->record($type, $id);
            }

            $class = Relation::getMorphedModel($type) ?? $type;

            // A file's own words naming its own address is not a use of it.
            if (is_a($class, Media::class, true)) {
                return;
            }

            $holders[$class . '#' . $id] = $record;
        };

        $isLibraryFile = in_array($media->model_type, MediaUse::morphTypes(new Site), true)
            && in_array($media->collection_name, MediaUse::LIBRARY_COLLECTIONS, true);

        if (! $isLibraryFile && $media->model_type !== null && $media->model_id !== null) {
            $owner = MediaUse::canReadOwners($media->model_type) ? $this->record($media->model_type, $media->model_id) : null;

            // A page that no longer exists uses nothing.
            if ($owner instanceof Model || ! is_a(Relation::getMorphedModel($media->model_type) ?? $media->model_type, Pageable::class, true)) {
                $add($media->model_type, $media->model_id);
            }
        }

        foreach (AssetAttachment::query()->withoutGlobalScopes()
            ->where('asset_type', $media->getMorphClass())
            ->where('asset_id', (string) $media->getKey())
            ->toBase()->get(['related_type', 'related_id']) as $attachment) {
            $add($attachment->related_type, $attachment->related_id);
        }

        foreach (PagePropertyValue::query()->withoutGlobalScopes()->where('media_id', $media->getKey())->distinct()->pluck('page_id') as $pageId) {
            $add(Page::class, $pageId);
        }

        foreach (TermPropertyValue::query()->withoutGlobalScopes()->where('media_id', $media->getKey())->distinct()->pluck('term_id') as $termId) {
            $add(Term::class, $termId);
        }

        foreach (ContentGraphEdge::query()->withoutGlobalScopes()
            ->whereIn('target_type', MediaUse::morphTypes($media))
            ->where('target_id', $media->getKey())
            ->toBase()->get(['source_type', 'source_id']) as $edge) {
            $add($edge->source_type, $edge->source_id);
        }

        foreach ($this->links[(int) $media->getKey()] ?? [] as $table => $rows) {
            $model = StoredText::modelFor($table);

            foreach ($rows as $row) {
                if ($model instanceof Model && $row !== null) {
                    // Not the morph name: a model without one throws when asked.
                    $add($model::class, $row);
                } else {
                    // A setting, or a table nothing is known about.
                    $holders[($table === TableName::physical('settings') ? 'settings' : $table) . '#' . $row] = null;
                }
            }
        }

        return $holders;
    }

    private function record(string $type, int|string $id): ?Model
    {
        if (! MediaUse::canReadOwners($type)) {
            return null;
        }

        $class = Relation::getMorphedModel($type) ?? $type;
        /** @var Model $model */
        $model = new $class;

        return $model->newQueryWithoutScopes()->whereKey($id)->first();
    }

    private function title(Model $record): string
    {
        foreach (['name', 'title'] as $attribute) {
            $value = $record->hasAttribute($attribute) ? $record->getAttribute($attribute) : null;

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return sprintf('%s #%s', RecordTypeName::one($record), $record->getKey());
    }

    private function url(Model $record): ?string
    {
        if (in_array(SoftDeletes::class, class_uses_recursive($record), true) && $record->getAttribute('deleted_at') !== null) {
            return null;
        }

        $type = class_basename($record);
        $resource = AdminSurfaceLookup::resourceIfRegistered($type)
            ?? ($record instanceof Pageable ? AdminSurfaceLookup::resourceIfRegistered('Page', mb_strtolower($type)) : null);

        try {
            return $resource !== null && $resource::hasPage('edit') && $resource::canEdit($record)
                ? $resource::getUrl('edit', ['record' => $record->getKey()])
                : null;
        } catch (RouteNotFoundException) {
            return null;
        } catch (Throwable $throwable) {
            report($throwable);

            return null;
        }
    }
}
