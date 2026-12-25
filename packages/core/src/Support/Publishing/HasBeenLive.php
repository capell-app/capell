<?php

declare(strict_types=1);

namespace Capell\Core\Support\Publishing;

use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Events\PagePublishedNow;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/** Whether visitors can ever have opened a record, so that its old address may be known outside the site. */
final class HasBeenLive
{
    public static function check(Model $record): bool
    {
        // A record without the date, or read without it, is not known to be a draft.
        $from = array_key_exists('visible_from', $record->getAttributes()) ? $record->getAttribute('visible_from') : null;

        if ($from === null || ! CarbonImmutable::parse($from)->isFuture()) {
            return true;
        }

        // Only the history tells a new draft from a page that was live and was taken back to one.
        return ! $record instanceof EventSourced || self::wasLiveBefore($record->aggregateUuid());
    }

    private static function wasLiveBefore(string $uuid): bool
    {
        $history = StoredEvent::query()->toBase()->where('aggregate_uuid', $uuid);

        if ((clone $history)->where('event_class', PagePublishedNow::class)->exists()) {
            return true;
        }

        return $history
            ->select(['id', 'created_at', 'event_properties->state->attributes->visible_from as visible_from'])
            ->whereNotNull('event_properties->state->attributes->visible_from')
            ->orderBy('id')
            ->lazy()
            ->contains(static function (object $version): bool {
                try {
                    return CarbonImmutable::parse($version->visible_from)->lessThanOrEqualTo(CarbonImmutable::parse($version->created_at));
                } catch (Throwable) {
                    return false;
                }
            });
    }
}
