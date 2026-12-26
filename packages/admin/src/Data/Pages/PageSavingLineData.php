<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Pages;

/** The one line above the form of a page with something waiting. `capell-admin::components.page-saving-line` shows it. */
final readonly class PageSavingLineData
{
    /**
     * @param  string  $text  "You have changes that are not live", or "Goes live 3 January, 09:00"
     * @param  string|null  $draftBy  "Draft by Anna, today 14:10", while the page has a draft
     * @param  string|null  $liveUrl  the page as visitors see it, while that is something else
     * @param  string|null  $hint  the dates in full, with their time zone
     */
    public function __construct(
        public string $text,
        public ?string $draftBy = null,
        public ?string $liveUrl = null,
        public bool $canDiscard = false,
        public bool $canChangeSchedule = false,
        public ?string $hint = null,
    ) {}
}
