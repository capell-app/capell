<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Activity;

use Spatie\LaravelData\Data;

/** One line of a record's activity: what happened, who did it and when. */
final class ActivityTimelineEntryData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly string $day,
        public readonly string $time,
        public readonly string $sentence,
        public readonly string $person,
        public readonly ReadableChangesData $changes,
        public readonly bool $isNew,
        public readonly bool $canRevert,
    ) {}
}
