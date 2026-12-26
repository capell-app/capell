<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Where a page stands for visitors. The badge beside its name says this and nothing else. */
enum PageStandingEnum: string implements HasColor, HasLabel
{
    case Live = 'live';

    /** Visitors have never seen it, or it was unpublished. */
    case Draft = 'draft';

    case Scheduled = 'scheduled';

    /** It came down on its date, or it is in the bin. */
    case NotLive = 'not-live';

    public function getLabel(): string
    {
        return (string) match ($this) {
            self::Live => __('capell-admin::page_saving.standing_live'),
            self::Draft => __('capell-admin::page_saving.standing_draft'),
            self::Scheduled => __('capell-admin::page_saving.standing_scheduled'),
            self::NotLive => __('capell-admin::page_saving.standing_not_live'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Live => 'success',
            self::Draft, self::NotLive => 'gray',
            self::Scheduled => 'warning',
        };
    }
}
