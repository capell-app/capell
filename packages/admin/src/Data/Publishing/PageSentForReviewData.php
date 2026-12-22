<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Publishing;

use Spatie\LaravelData\Data;

final class PageSentForReviewData extends Data
{
    public function __construct(
        /** The page was waiting already, so nobody was told a second time. */
        public readonly bool $wasAlreadyWaiting,
        public readonly int $peopleTold,
    ) {}
}
