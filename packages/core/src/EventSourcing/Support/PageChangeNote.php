<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Support;

/** What the history says about a change that a package made to a page. */
final readonly class PageChangeNote
{
    /**
     * @param  bool  $isRestorable  false when the change reached further than the page, so that putting the page back to
     *                              this version would do only part of it
     */
    public function __construct(
        public ?string $label = null,
        public bool $isRestorable = true,
    ) {}
}
