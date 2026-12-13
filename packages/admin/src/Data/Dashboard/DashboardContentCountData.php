<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Dashboard;

use Spatie\LaravelData\Data;

/** One tile in the dashboard's content status row: a count that links to the list it counts. */
final class DashboardContentCountData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly int $count,
        public readonly ?string $url = null,
        public readonly int $sort = 100,
    ) {}
}
