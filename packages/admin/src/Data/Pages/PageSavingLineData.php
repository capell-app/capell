<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Pages;

use Spatie\LaravelData\Data;

/** The one line above the form of a page with something waiting. `capell-admin::components.page-saving-line` shows it. */
final class PageSavingLineData extends Data
{
    /**
     * @param  string  $text  "You have changes that are not live", or "Goes live 3 January, 09:00"
     * @param  string|null  $draftBy  "Draft by Anna, today 14:10", while the page has a draft
     * @param  string|null  $liveUrl  the page as visitors see it, while that is something else
     * @param  string|null  $hint  the dates in full, with their time zone
     */
    public function __construct(
        public readonly string $text,
        public readonly ?string $draftBy = null,
        public readonly ?string $liveUrl = null,
        public readonly bool $canDiscard = false,
        public readonly bool $canChangeSchedule = false,
        public readonly ?string $hint = null,
    ) {}
}
