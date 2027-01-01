<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Core\EventSourcing\Aggregates\CapellAggregateRoot;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\Models\Contracts\Translatable;
use Capell\Core\Models\PageRevision;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Spatie\MediaLibrary\HasMedia;

/**
 * Where a record stands: its latest recorded version, or when it was last saved if it records none.
 * An open editor compares this with where its form started, to tell a save made elsewhere from its own.
 */
final class RecordSaves
{
    /** Where a version says whose it is. */
    private const string WORKSPACE = 'meta_data->' . CapellAggregateRoot::META_WORKSPACE_ID;

    /** Every save, publish and schedule of a page records a version, including saves that only change its content. */
    public static function version(Model $record): int
    {
        $uuid = self::uuidOf($record);

        if ($uuid === null) {
            return 0;
        }

        return (int) StoredEvent::query()->where('aggregate_uuid', $uuid)->max('aggregate_version');
    }

    /**
     * The versions of this record recorded after that one. A page and its staged copies share one line of
     * versions, and those of another copy hold other words. One recorded before versions said whose they are counts.
     *
     * @param  list<int>  $workspaces  other workspaces to count too, with 0 for the page itself
     */
    public static function versionsAfter(Model $record, int $version, array $workspaces = []): Builder
    {
        return StoredEvent::query()->toBase()
            ->where('aggregate_uuid', self::uuidOf($record))
            ->where('aggregate_version', '>', $version)
            ->where(static fn (Builder $query): Builder => $query
                ->whereNull(self::WORKSPACE)
                ->orWhereIn(self::WORKSPACE, array_values(array_unique([self::workspaceOf($record), ...$workspaces]))));
    }

    /**
     * The saves of the record after it was at this version, or after this time for one that records no versions.
     * The newest comes first. A save nobody was signed in for has no editor.
     *
     * @param  list<int>  $workspaces  other workspaces to count too, with 0 for the page itself
     * @return list<array{editor: int|string|null, at: DateTimeInterface}>
     */
    public static function since(Model $record, int $version, int $savedAt, array $workspaces = []): array
    {
        if (self::version($record) > 0) {
            // Each version holds the whole page, so only who saved it and when is read.
            return array_values(self::versionsAfter($record, $version, $workspaces)
                ->orderByDesc('aggregate_version')
                ->get(['meta_data', 'created_at'])
                ->map(static fn (object $saved): array => ['editor' => self::editorOf($saved->meta_data), 'at' => CarbonImmutable::parse($saved->created_at)])
                ->all());
        }

        // The words are saved in rows of their own, which name who saved them.
        $rows = [$record, ...($record instanceof Translatable ? $record->translations()->get()->all() : [])];
        $saves = [];

        foreach ($rows as $row) {
            $rowSavedAt = $row->getAttribute('updated_at');

            if ($rowSavedAt instanceof DateTimeInterface && $rowSavedAt->getTimestamp() > $savedAt) {
                // Not every record says who saved it.
                $editor = $row->getAttributes()['updated_by'] ?? null;
                $saves[] = ['editor' => is_int($editor) || is_string($editor) ? $editor : null, 'at' => $rowSavedAt];
            }
        }

        usort($saves, static fn (array $one, array $other): int => $other['at'] <=> $one['at']);

        return $saves;
    }

    /** The versions of this record alone. One that does not say whose it is counts as the page's. */
    public static function versionsOf(Model $record): Builder
    {
        $workspace = self::workspaceOf($record);

        return StoredEvent::query()->toBase()
            ->where('aggregate_uuid', self::uuidOf($record))
            ->where(static fn (Builder $query): Builder => $query
                ->where(self::WORKSPACE, $workspace)
                ->when($workspace === 0, static fn (Builder $ofPage): Builder => $ofPage->orWhereNull(self::WORKSPACE)));
    }

    /** The versions in the same line that are of another staged copy than this record. */
    public static function versionsOfOtherCopies(Model $record): Builder
    {
        return StoredEvent::query()->toBase()
            ->where('aggregate_uuid', self::uuidOf($record))
            ->whereNotNull('aggregate_version')
            ->whereNotNull(self::WORKSPACE)
            ->whereNotIn(self::WORKSPACE, [0, self::workspaceOf($record)]);
    }

    /** For the version in the row of the outer query: 1 when it says it cannot be restored, otherwise nothing. */
    public static function notRestorable(): Builder
    {
        return StoredEvent::query()->toBase()
            ->selectRaw('1')
            ->whereColumn('aggregate_uuid', (new PageRevision)->qualifyColumn('page_uuid'))
            ->whereColumn('aggregate_version', (new PageRevision)->qualifyColumn('version'))
            ->where('meta_data->' . CapellAggregateRoot::META_IS_RESTORABLE, false)
            ->limit(1);
    }

    /** The workspace this record is staged in, or 0 for the page itself. */
    public static function workspaceOf(Model $record): int
    {
        return (int) ($record->getAttributes()['workspace_id'] ?? 0);
    }

    /** When the record or its text was last saved: a change to the text alone leaves the record's own time as it was. */
    public static function savedAt(Model $record): ?DateTimeInterface
    {
        $times = [$record->getAttribute('updated_at')];

        if ($record instanceof Translatable) {
            $times[] = $record->translations()->latest('updated_at')->first()?->getAttribute('updated_at');
        }

        $times = array_filter($times, static fn (mixed $time): bool => $time instanceof DateTimeInterface);

        return $times === [] ? null : max($times);
    }

    /**
     * What the record holds, as a hash, for one that records no versions: deleting and restoring such a record
     * saves it again without changing anything. Null when it cannot be told, so its time decides.
     */
    public static function state(Model $record): ?string
    {
        $registry = resolve(EventSourcedRegistry::class);
        $stored = $registry->isRegistered($record) ? $record->fresh() : null;

        if (! $stored instanceof Model) {
            return null;
        }

        $state = $registry->serializerFor($stored)->capture($stored);
        // Visits are counted on the addresses, and photos are not part of a version.
        $urls = array_map(static fn (array $url): array => Arr::except($url, ['hit_count', 'last_hit_at']), $state['pageUrls'] ?? []);
        $photos = array_map(
            static fn (Model $owner): array => $owner instanceof HasMedia ? $owner->media()->orderBy('id')->pluck('order_column', 'uuid')->all() : [],
            [$stored, ...($stored instanceof Translatable ? $stored->translations()->orderBy('id')->get()->all() : [])],
        );

        return hash('xxh128', serialize([[...$state, 'pageUrls' => $urls], $photos]));
    }

    /** The version, or the time for a record without versions. */
    public static function latest(Model $record): int
    {
        return self::version($record) ?: (int) self::savedAt($record)?->getTimestamp();
    }

    /** Who recorded a version, from what it says about itself. */
    public static function editorOf(mixed $metaData): int|string|null
    {
        $metaData = is_string($metaData) ? json_decode($metaData, true) : null;
        $editor = is_array($metaData) ? ($metaData[CapellAggregateRoot::META_ACTOR_ID] ?? null) : null;

        return is_int($editor) || is_string($editor) ? $editor : null;
    }

    /** Its versions are kept under this. A record of a kind that has no such column, such as a menu, keeps none. */
    private static function uuidOf(Model $record): ?string
    {
        $uuid = $record->getAttributes()['uuid'] ?? null;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }
}
