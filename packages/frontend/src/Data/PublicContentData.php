<?php

declare(strict_types=1);

namespace Capell\Frontend\Data;

use Capell\Core\Contracts\PublicRenderData;
use Illuminate\Contracts\Support\Htmlable;
use Spatie\LaravelData\Data;

/** The translated heading and rendered body of a public content block. */
final class PublicContentData extends Data implements PublicRenderData
{
    public function __construct(
        public readonly ?string $title,
        public readonly string $bodyHtml,
        public readonly bool $roundedImages,
        public readonly ?int $imageHeight,
        /** What stands in the heading: the title, or the page's formatted heading. The title itself is always plain. */
        public readonly Htmlable|string $heading = '',
    ) {}
}
