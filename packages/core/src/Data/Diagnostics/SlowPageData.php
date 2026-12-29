<?php

declare(strict_types=1);

namespace Capell\Core\Data\Diagnostics;

use Capell\Core\Enums\Diagnostics\NotStoredReason;
use Capell\Core\Enums\Diagnostics\SlowPageCause;
use Capell\Core\Enums\Diagnostics\SlowPageKind;
use Illuminate\Support\Number;
use Spatie\LaravelData\Data;

/** One slow page or screen over the last week. Times are of its slow requests only, on average unless they say worst. */
final class SlowPageData extends Data
{
    /** As often as this the same database query, and running it once is the first thing to do. */
    private const int MANY_REPEATS = 10;

    private const int MANY_QUERIES = 100;

    public function __construct(
        public readonly string $key,
        public readonly SlowPageKind $kind,
        public readonly string $name,
        public readonly ?string $label,
        public readonly ?string $link,
        public readonly ?int $siteId,
        public readonly bool $isUpdate,
        public readonly int $times,
        public readonly int $usualMilliseconds,
        public readonly int $worstMilliseconds,
        public readonly int $databaseMilliseconds,
        public readonly int $queries,
        public readonly int $repeats,
        public readonly ?string $repeatedQuery,
        public readonly int $peakMemory,
        public readonly ?NotStoredReason $notStored,
    ) {}

    /** "1.4", or "1,4" where the language writes it so: one decimal, so a list can be compared at a glance. */
    public static function seconds(int $milliseconds): string
    {
        return (string) Number::format($milliseconds / 1000, precision: 1, locale: app()->getLocale());
    }

    public function cause(): SlowPageCause
    {
        return match (true) {
            $this->repeats >= self::MANY_REPEATS => SlowPageCause::RepeatedQuery,
            $this->databaseMilliseconds * 2 >= $this->usualMilliseconds => SlowPageCause::Database,
            $this->queries >= self::MANY_QUERIES => SlowPageCause::ManyQueries,
            $this->notStored?->isEveryVisit() === true => SlowPageCause::NotStored,
            default => SlowPageCause::Building,
        };
    }

    /** What to call it without the admin's own words, as in a terminal. */
    public function plainName(): string
    {
        return ($this->label ?? $this->name) . ($this->link === null ? '' : ' (' . $this->link . ')');
    }
}
