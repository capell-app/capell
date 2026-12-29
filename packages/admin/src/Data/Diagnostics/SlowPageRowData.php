<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Diagnostics;

use Spatie\LaravelData\Data;

/** One slow page in the words of Site health. */
final class SlowPageRowData extends Data
{
    /**
     * @param  list<string>  $causes
     * @param  array<string, string>  $details  For developers: a heading and what was measured.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly string $summary,
        public readonly array $causes,
        public readonly string $advice,
        public readonly ?string $url,
        public readonly array $details,
    ) {}
}
