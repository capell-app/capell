<?php

declare(strict_types=1);

namespace Capell\Admin\Data\ProblemReports;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/** One error, already cleaned: the raw message and its paths never leave the reader. */
final class RecentErrorData extends Data
{
    /**
     * @param  string|null  $location  Null for a file of the application itself, empty when the log names no file.
     * @param  list<string>  $trace  Files of published packages the error passed through, nearest first.
     */
    public function __construct(
        public readonly string $key,
        public readonly CarbonImmutable $happenedAt,
        public readonly ?string $class,
        public readonly string $message,
        public readonly ?string $location,
        public readonly array $trace,
    ) {}
}
