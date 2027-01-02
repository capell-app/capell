<?php

declare(strict_types=1);

namespace Capell\Admin\Data;

use Spatie\LaravelData\Data;

final class PageRestoreResultData extends Data
{
    public function __construct(
        public readonly bool $restored,
        public readonly ?string $notice = null,
        /** Why nothing was restored, when there is something the person can do about it. */
        public readonly ?string $refusal = null,
        /** Where the page is now, when another page has its old address. */
        public readonly ?string $newAddress = null,
    ) {}
}
