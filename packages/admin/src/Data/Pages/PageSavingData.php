<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Pages;

use Capell\Admin\Actions\Pages\ResolvePageSavingAction;
use Capell\Admin\Enums\PageStandingEnum;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
use Spatie\LaravelData\Data;

/** How one person saves one page: the answer of {@see ResolvePageSavingAction}, the same for every editor of the page. */
final class PageSavingData extends Data
{
    /**
     * @param  SaveButtonEnum|null  $main  null when this person cannot save the page here
     * @param  list<SaveButtonEnum|SaveMenuEnum>  $menu  what the arrow on it holds first, in this order
     * @param  bool  $hasPreview  whether visitors do not see all of the page yet, so there is something to preview before anything is typed
     */
    public function __construct(
        public readonly PageStandingEnum $standing,
        public readonly ?SaveButtonEnum $main = null,
        public readonly array $menu = [],
        public readonly ?PageSavingLineData $line = null,
        public readonly bool $hasPreview = false,
    ) {}

    /** Whether this way of saving is the main button or in its menu. */
    public function offers(SaveButtonEnum|SaveMenuEnum $way): bool
    {
        return in_array($way, [$this->main, ...$this->menu], true)
            || ($way === SaveButtonEnum::SaveDraft && in_array(SaveMenuEnum::SaveDraft, $this->menu, true));
    }

    /** Whether the main button keeps the change for the date it goes live on. Publishing at once stands behind the arrow then. */
    public function keepsItsDate(): bool
    {
        return $this->main === SaveButtonEnum::SaveDraft && in_array(SaveButtonEnum::Publish, $this->menu, true);
    }

    /** What the main button says. */
    public function mainLabel(): ?string
    {
        return $this->keepsItsDate() ? SaveButtonEnum::Save->getLabel() : $this->main?->getLabel();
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
