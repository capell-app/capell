<?php

declare(strict_types=1);

namespace Capell\Core\Data\FirstRun;

use Spatie\LaravelData\Data;

/**
 * How far the person has got through guided setup's last step: publish the site, change a line
 * on a page, then bring the earlier version of that page back. Each flag is read from the page's
 * history, so it can never be ticked by anything but the action itself.
 */
final class GuidedSetupTryItStateData extends Data
{
    public function __construct(
        public readonly bool $published = false,
        public readonly bool $edited = false,
        public readonly bool $restored = false,
        public readonly ?string $pageUuid = null,
    ) {}

    public function complete(): bool
    {
        return $this->published && $this->edited && $this->restored;
    }
}
