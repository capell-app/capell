<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Support\Contracts\HasLabel;
use Override;

/** How often a group sends. Daily and weekly are for summaries; the extension keeps the schedule, Capell shows it. */
enum NotificationFrequencyEnum: string implements HasLabel
{
    case AtOnce = 'at_once';
    case Daily = 'daily';
    case Weekly = 'weekly';

    #[Override]
    public function getLabel(): string
    {
        return (string) match ($this) {
            self::AtOnce => __('capell-admin::notification_preferences.frequency_at_once'),
            self::Daily => __('capell-admin::notification_preferences.frequency_daily'),
            self::Weekly => __('capell-admin::notification_preferences.frequency_weekly'),
        };
    }
}
