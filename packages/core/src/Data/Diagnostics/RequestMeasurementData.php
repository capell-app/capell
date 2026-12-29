<?php

declare(strict_types=1);

namespace Capell\Core\Data\Diagnostics;

use Spatie\LaravelData\Data;

/** What one request cost, up to the moment its answer was ready. */
final class RequestMeasurementData extends Data
{
    /** @param  array<string, int>  $statements  Each statement without its values, and how often it ran. */
    public function __construct(
        public readonly int $milliseconds,
        public readonly int $databaseMilliseconds = 0,
        public readonly int $queries = 0,
        public readonly array $statements = [],
        public readonly int $peakMemory = 0,
    ) {}
}
