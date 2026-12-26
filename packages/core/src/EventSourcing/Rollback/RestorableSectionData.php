<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Rollback;

use Spatie\LaravelData\Data;

/** What a restore would leave in one section of a page, and what the person restoring should know about it. */
final class RestorableSectionData extends Data
{
    /**
     * @param  array<array-key, mixed>  $state
     * @param  list<string>  $notes  one sentence for each thing that stays as it is
     */
    public function __construct(
        public readonly array $state,
        public readonly array $notes = [],
    ) {}
}
