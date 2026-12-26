<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Pages;

use Capell\Admin\Actions\Pages\ResolvePageSavingAction;
use Capell\Admin\Enums\PageStandingEnum;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;

/** How one person saves one page: the answer of {@see ResolvePageSavingAction}, the same for every editor of the page. */
final readonly class PageSavingData
{
    /**
     * @param  SaveButtonEnum|null  $main  null when this person cannot save the page here
     * @param  SaveButtonEnum|null  $beside  the quieter button beside it
     * @param  list<SaveMenuEnum>  $menu  what the arrow holds; without anything there is no arrow
     */
    public function __construct(
        public PageStandingEnum $standing,
        public ?SaveButtonEnum $main = null,
        public ?SaveButtonEnum $beside = null,
        public array $menu = [],
        public ?PageSavingLineData $line = null,
    ) {}

    public function offers(SaveButtonEnum|SaveMenuEnum $way): bool
    {
        return $way instanceof SaveMenuEnum
            ? in_array($way, $this->menu, true)
            : in_array($way, [$this->main, $this->beside], true);
    }

    /** What Cmd/Ctrl+S does. It never puts a page or a draft live that was not live before. */
    public function shortcut(): ?SaveButtonEnum
    {
        return match (true) {
            $this->main === SaveButtonEnum::Save => SaveButtonEnum::Save,
            $this->offers(SaveButtonEnum::SaveDraft) => SaveButtonEnum::SaveDraft,
            default => null,
        };
    }
}
