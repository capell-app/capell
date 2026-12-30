<?php

declare(strict_types=1);

namespace Capell\Frontend\Data;

use Capell\Core\Contracts\PublicRenderData;
use Capell\Frontend\Enums\PublicMediaKind;
use Spatie\LaravelData\Data;

final class PublicMediaSourceData extends Data implements PublicRenderData
{
    public function __construct(
        public readonly PublicMediaKind $kind,
        /** The address a browser opens; empty when the item has none. */
        public readonly string $url,
        /** The type to announce to the browser; null leaves it to look at the file. */
        public readonly ?string $mimeType = null,
        /** The picture shown before a film plays. */
        public readonly ?string $poster = null,
    ) {}
}
