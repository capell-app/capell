<?php

declare(strict_types=1);

namespace Capell\Frontend\Data;

/**
 * One public render data cache entry. The model identities let a cache hit
 * declare the models the render showed; null means they were not captured.
 *
 * The entry is current while none of the records it shows has changed since
 * its request opened, and until the next date on which one starts or stops
 * showing. See RenderedModelChangeLog.
 */
final readonly class CachedPublicPageRenderData
{
    public function __construct(
        public PublicPageRenderData $renderData,
        public ?RenderedModelIdentitiesData $modelIdentities,
        /** @var list<string> */
        public array $shownRecords = [],
        public int $openedAt = 0,
        public ?int $changesAt = null,
    ) {}
}
