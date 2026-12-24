<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Core\EventSourcing\Models\StoredEvent;
use Capell\Core\Models\Contracts\Translatable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Where a record stands: its latest recorded version, or when it was last saved if it records none.
 * An open editor compares this with where its form started, to tell a save made elsewhere from its own.
 */
final class RecordSaves
{
    /** Every save, publish and schedule of a page records a version, including saves that only change its content. */
    public static function version(Model $record): int
    {
        $uuid = $record->getAttribute('uuid');

        if (! is_string($uuid) || $uuid === '') {
            return 0;
        }

        return (int) StoredEvent::query()->where('aggregate_uuid', $uuid)->max('aggregate_version');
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

    /** The version, or the time for a record without versions. */
    public static function latest(Model $record): int
    {
        return self::version($record) ?: (int) self::savedAt($record)?->getTimestamp();
    }
}
