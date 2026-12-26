<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

/** All that the arrow joined to the main button can hold. */
enum SaveMenuEnum: string implements HasIcon, HasLabel
{
    case SaveAsDraft = 'save-as-draft';

    case Schedule = 'schedule';

    case Unpublish = 'unpublish';

    public function getLabel(): string
    {
        return (string) match ($this) {
            self::SaveAsDraft => __('capell-admin::page_saving.save_as_draft'),
            self::Schedule => __('capell-admin::page_saving.schedule'),
            self::Unpublish => __('capell-admin::page_saving.unpublish'),
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::SaveAsDraft => 'heroicon-m-bookmark',
            self::Schedule => 'heroicon-m-calendar',
            self::Unpublish => 'heroicon-m-eye-slash',
        };
    }
}
