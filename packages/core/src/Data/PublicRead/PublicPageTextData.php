<?php

declare(strict_types=1);

namespace Capell\Core\Data\PublicRead;

use Spatie\LaravelData\Data;

/**
 * The parts of a page's own text that visitors may read.
 *
 * @experimental
 */
final class PublicPageTextData extends Data
{
    /** @param  string|array<array-key, mixed>|null  $content */
    public function __construct(
        public string|array|null $content = null,
        public ?string $summary = null,
        public ?string $description = null,
    ) {}
}
