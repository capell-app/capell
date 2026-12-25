<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Activity;

use Spatie\LaravelData\Data;

/** What an editor knows, in the order they think of it, and apart from it what only a developer looks for. */
final class ReadableChangesData extends Data
{
    /**
     * @param  list<ReadableChangeData>  $changes
     * @param  list<ReadableChangeData>  $technical
     */
    public function __construct(
        public readonly array $changes,
        public readonly array $technical,
    ) {}
}
