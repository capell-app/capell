<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Diagnostics;

use Spatie\LaravelData\Data;

/** One slow page in the words of Site health. */
final class SlowPageRowData extends Data
{
    /**
     * @param  array<string, string>  $details  For developers: a heading and what was measured.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $title,
        public readonly string $summary,
        /** Why it is slow and what to do. */
        public readonly string $reason,
        public readonly ?string $url,
        public readonly array $details,
        /** Whether it belongs to no single site, such as a screen of the admin. */
        public readonly bool $shared,
    ) {}
}
