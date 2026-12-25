<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Pages;

use Capell\Admin\Contracts\Pages\PageEditorProvider;

/** A package's editor that the signed-in person may use for one page, with its address. */
final readonly class OfferedPageEditorData
{
    public function __construct(
        public PageEditorProvider $provider,
        public string $url,
    ) {}
}
