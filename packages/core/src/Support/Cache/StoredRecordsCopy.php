<?php

declare(strict_types=1);

namespace Capell\Core\Support\Cache;

/**
 * Records as they lie in the cache store: plain rows, see StoredRecords.
 *
 * It is an object on purpose. A store that gives back no objects still gives back what is in this one, and a
 * server that runs an earlier release takes it for a copy it cannot use and builds its own, as it did before.
 */
final readonly class StoredRecordsCopy
{
    /** @param  array{version: int, root: mixed, models: list<array<string, mixed>>}  $records */
    public function __construct(public array $records) {}
}
