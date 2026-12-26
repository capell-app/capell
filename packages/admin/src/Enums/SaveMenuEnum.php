<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

/** The ways of saving that the arrow joined to the main button can hold, in this order. */
enum SaveMenuEnum: string implements HasIcon, HasLabel
{
    /** Of a page that is not live, or of a draft that waits. */
    case SaveDraft = 'save-draft';

    /** Of a live page without a draft: starts one. */
    case SaveAsDraft = 'save-as-draft';

    case Schedule = 'schedule';

    case Unpublish = 'unpublish';

    public function getLabel(): string
    {
        return (string) match ($this) {
            self::SaveDraft => __('capell-admin::page_saving.save_draft'),
            self::SaveAsDraft => __('capell-admin::page_saving.save_as_draft'),
            self::Schedule => __('capell-admin::page_saving.schedule'),
            self::Unpublish => __('capell-admin::page_saving.unpublish'),
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::SaveDraft, self::SaveAsDraft => 'heroicon-m-bookmark',
            self::Schedule => 'heroicon-m-calendar',
            self::Unpublish => 'heroicon-m-eye-slash',
        };
    }
}
