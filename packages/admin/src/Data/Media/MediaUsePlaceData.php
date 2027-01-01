<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Media;

use Spatie\LaravelData\Data;

/** A place that uses a file, which this person may see. */
final class MediaUsePlaceData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly ?string $url,
        public readonly string $type = '',
        // Only in an earlier version, which nobody can edit.
        public readonly bool $inHistory = false,
    ) {}
}
