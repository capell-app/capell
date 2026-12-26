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
     * @param  list<SaveMenuEnum>  $menu  what the arrow on it holds first, in this order
     * @param  bool  $hasPreview  whether visitors do not see all of the page yet, so there is something to preview before anything is typed
     */
    public function __construct(
        public PageStandingEnum $standing,
        public ?SaveButtonEnum $main = null,
        public array $menu = [],
        public ?PageSavingLineData $line = null,
        public bool $hasPreview = false,
    ) {}

    /** Whether this way of saving is the main button or in its menu. */
    public function offers(SaveButtonEnum|SaveMenuEnum $way): bool
    {
        return in_array($way, [$this->main, ...$this->menu], true)
            || ($way === SaveButtonEnum::SaveDraft && in_array(SaveMenuEnum::SaveDraft, $this->menu, true));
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
