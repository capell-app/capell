<?php

declare(strict_types=1);

namespace Capell\Core\Support\Publishing;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Models\StoredEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Whether visitors can ever have opened a record, so that its old address may be known outside the site.
 *
 * Says no only when the history shows it. A redirect too many does no harm; one too few loses visitors.
 */
final class HasBeenLive
{
    public static function check(Model $record): bool
    {
        // A record without the date, or read without it, is not known to be a draft.
        $from = array_key_exists('visible_from', $record->getAttributes()) ? $record->getAttribute('visible_from') : null;

        if ($from === null || ! CarbonImmutable::parse($from)->isFuture() || ! $record instanceof EventSourced) {
            return true;
        }

        // An address that is already forwarded was known once, and its redirect has to follow the page.
        if ($record instanceof Pageable && $record->pageUrls()->where('type', UrlTypeEnum::Redirect)->exists()) {
            return true;
        }

        return self::wasLiveBefore($record->aggregateUuid(), CarbonImmutable::parse($from));
    }

    private static function wasLiveBefore(string $uuid, CarbonImmutable $from): bool
    {
        $versions = StoredEvent::query()->toBase()
            ->where('aggregate_uuid', $uuid)
            ->whereNotNull('event_properties->state')
            ->orderBy('id')
            ->get(['created_at', 'event_properties->state->attributes->visible_from as visible_from']);

        try {
            // A date that has changed was changed by a step of publishing, which may have left no version.
            if ($versions->isEmpty() || ! CarbonImmutable::parse($versions[0]->visible_from ?? 'now')->isSameSecond($from)) {
                return true;
            }

            // Each version was the page until the next one was written, so its date can have come in between.
            foreach ($versions as $position => $version) {
                $until = CarbonImmutable::parse($versions->get($position + 1)->created_at ?? 'now');

                if ($version->visible_from === null || CarbonImmutable::parse($version->visible_from)->lessThanOrEqualTo($until)) {
                    return true;
                }
            }
        } catch (Throwable) {
            return true;
        }

        return false;
    }
}
