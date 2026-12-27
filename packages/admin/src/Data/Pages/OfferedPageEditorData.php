<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Pages;

use Capell\Admin\Contracts\Pages\PageEditorProvider;

/** A package's editor for one page, with its address. Without an address the signed-in person may not open it for that page. */
final readonly class OfferedPageEditorData
{
    public function __construct(
        public PageEditorProvider $provider,
        public ?string $url,
    ) {}
}
