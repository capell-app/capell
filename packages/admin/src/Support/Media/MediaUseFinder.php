<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Media;

use Capell\Admin\Data\Media\MediaUseData;
use Capell\Admin\Data\Media\MediaUsePlaceData;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageDraft;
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
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Throwable;

/**
 * Finds the places that use a file, for the screens that list them and for the check before a delete.
 *
 * Reading the stored text is the costly part, so it is read once for all files. A delete always asks again
 * ({@see self::fresh()}). The list keeps the answer for a minute, so a large site does not read all its text at each click.
 */
final class MediaUseFinder
{
    /** The list may be this many seconds behind; opening one file and deleting always read the text itself. */
    private const int LINKS_KEPT_FOR = 60;

    private const string LINKS_KEY = 'capell-admin.media-links';

    /** Records that are part of another one, with the columns that name it. */
    private const array PART_OF = [
        EditorScratchDraft::class => ['record_type', 'record_id'],
        PageDraft::class => ['record_type', 'record_id'],
        Translation::class => ['translatable_type', 'translatable_id'],
    ];

    private bool $primed = false;

    /** @var array<int, MediaUseData> */
    private array $found = [];

    /** @var array<int, array<string, list<int|string|null>>> */
    private array $links = [];

    /** @var array<int, bool> whether the text could be read for a file */
    private array $read = [];

    /** A page in the trash is on no list of pages, so its name alone leaves people looking for it. */
    public static function placeName(string $name, Model $record): string
    {
        return in_array(SoftDeletes::class, class_uses_recursive($record), true) && $record->getAttribute('deleted_at') !== null
            ? (string) __('capell-admin::media_usage.place_in_trash', ['name' => $name])
            : $name;
    }

    /** The files a list could show, read together: the text is then read once a request, not once a file. */
    public function primeAll(): void
    {
        if ($this->primed) {
            return;
        }

        $this->primed = true;
        $media = Media::query()->withoutGlobalScopes()->get();
        $links = Cache::get(self::LINKS_KEY);

        if (! is_array($links)) {
            $unreadable = null;
            $links = MediaLinkedInText::linksTo($media, $unreadable);

            if ($unreadable !== null) {
                $this->keep($media, $links, false);

                return;
            }

            Cache::put(self::LINKS_KEY, $links, self::LINKS_KEPT_FOR);
        }

        $this->keep($media, $links, true);
    }

    /** @return list<int> the files that stored text links to, and every file when the text cannot be read */
    public function linkedKeys(): array
    {
        $this->primeAll();

        return array_keys(array_filter($this->read, fn (bool $read, int $key): bool => ! $read || $this->links[$key] !== [], ARRAY_FILTER_USE_BOTH));
    }

    public function for(Media $media): MediaUseData
    {
        $key = (int) $media->getKey();

        if (! array_key_exists($key, $this->found)) {
            $this->primeAll();
            $this->found[$key] = $this->find($media);
        }

        return $this->found[$key];
    }

    public function fresh(Media $media): MediaUseData
    {
        $key = (int) $media->getKey();
        unset($this->found[$key], $this->read[$key], $this->links[$key]);
        $this->found[$key] = $this->find($media);
        $kept = Cache::get(self::LINKS_KEY);

        // The text has changed since the list read it, so the list reads it again.
        if (is_array($kept) && ($kept[$key] ?? []) !== $this->links[$key]) {
            Cache::forget(self::LINKS_KEY);
        }

        return $this->found[$key];
    }

    /** Whether anything but the record it belongs to uses the file. What cannot be read counts as a use. */
    public function isUsedBeside(Media $media, Model $owner): bool
    {
        $this->primeAll();

        if (! ($this->read[(int) $media->getKey()] ?? false)) {
            return true;
        }

        [$holders] = $this->pastApart($this->holders($media));

        return array_any($holders, static fn (?Model $holder): bool => ! $holder instanceof Model || ! $holder->is($owner));
    }

    /**
     * @param  iterable<Media>  $media
     * @param  array<int, array<string, list<int|string|null>>>  $links
     */
    private function keep(iterable $media, array $links, bool $read): void
    {
        foreach ($media as $file) {
            $key = (int) $file->getKey();

            // What was read for one file a moment ago is newer.
            if (! array_key_exists($key, $this->read)) {
                $this->links[$key] = $links[$key] ?? [];
                $this->read[$key] = $read;
            }
        }
    }

    private function find(Media $media): MediaUseData
    {
        $key = (int) $media->getKey();

        if (! array_key_exists($key, $this->read)) {
            $unreadable = null;
            $links = MediaLinkedInText::linksTo([$media], $unreadable);
            $this->keep([$media], $links, $unreadable === null);
        }

        $certain = $this->read[$key];
        $access = SiteAccess::current();
        $places = [];
        $hidden = [];
        $onlyPages = true;
        [$holders, $inHistory] = $this->pastApart($this->holders($media));

        foreach ($holders as $id => $holder) {
            if (! $holder instanceof Model) {
                $hidden[$id] = true;
                $onlyPages = false;

                continue;
            }

            $onlyPages = $onlyPages && $holder instanceof Pageable;

            if ($access->canUseRecord($holder)) {
                $name = self::placeName($this->title($holder), $holder);
                $past = isset($inHistory[$id]);
                $places[$id] = new MediaUsePlaceData(
                    $id,
                    $past ? (string) __('capell-admin::media_usage.place_in_history', ['name' => $name]) : $name,
                    $this->url($holder),
                    RecordTypeName::one($holder),
                    $past,
                );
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
        /** @var array<string, array<int|string, true>> $named */
        $named = [];
        $add = static function (?string $type, int|string|null $id) use (&$named): void {
            if ($type !== null && $id !== null) {
                $named[Relation::getMorphedModel($type) ?? $type][$id] = true;
            }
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

        // First what is part of something else: a translation of what it translates, a draft of the page it is for.
        foreach (self::PART_OF as $class => [$type, $id]) {
            $parts = array_keys($named[$class] ?? []);
            unset($named[$class]);

            foreach ($this->records($class, $parts) as $key => $part) {
                $part instanceof Model
                    ? $add($part->getAttribute($type), $part->getAttribute($id))
                    : $holders[$class . '#' . $key] = null;
            }
        }

        // A file's own words naming its own address is not a use of it.
        $named = array_filter($named, static fn (string $class): bool => ! is_a($class, Media::class, true), ARRAY_FILTER_USE_KEY);

        foreach ($named as $class => $ids) {
            foreach ($this->records($class, array_keys($ids)) as $key => $record) {
                $holders[$class . '#' . $key] = $record;
            }
        }

        return $holders;
    }

    /**
     * A stored earlier version, such as Publishing Studio keeps, cannot be opened by itself. It stands for the record it
     * is a version of, marked as history unless that record shows the file now.
     *
     * @param  array<string, Model|null>  $holders
     * @return array{array<string, Model|null>, array<string, true>} the holders, and which of them are history only
     */
    private function pastApart(array $holders): array
    {
        $current = [];
        $past = [];

        foreach ($holders as $id => $holder) {
            $type = $holder?->getAttributes()['revisionable_type'] ?? null;
            $key = $holder?->getAttributes()['revisionable_id'] ?? null;
            $owner = is_string($type) && $key !== null ? $this->record($type, $key) : null;

            if ($owner instanceof Model) {
                $past[$owner::class . '#' . $owner->getKey()] = $owner;
            } else {
                $current[$id] = $holder;
            }
        }

        $past = array_diff_key($past, $current);

        return [[...$current, ...$past], array_fill_keys(array_keys($past), true)];
    }

    private function record(string $type, int|string $id): ?Model
    {
        return $this->records(Relation::getMorphedModel($type) ?? $type, [$id])[$id];
    }

    /**
     * The records with these keys, in few queries: a picture can be on a thousand pages. Null stands for one that is
     * gone or cannot be read.
     *
     * @param  list<int|string>  $ids
     * @return array<int|string, Model|null>
     */
    private function records(string $class, array $ids): array
    {
        $records = array_fill_keys($ids, null);

        if ($ids === [] || ! MediaUse::canReadOwners($class)) {
            return $records;
        }

        /** @var Model $model */
        $model = new $class;

        foreach (array_chunk($ids, 500) as $some) {
            foreach ($model->newQueryWithoutScopes()->whereKey($some)->get() as $record) {
                $records[$record->getKey()] = $record;
            }
        }

        return $records;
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
