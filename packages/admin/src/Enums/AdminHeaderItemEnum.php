<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Support\Contracts\HasLabel;
use Override;

/**
 * Capell's own header items that a site can switch off in the admin settings. Package items
 * in the Tools menu use their HeaderMenuItem key in the same AdminSettings::$header_items map.
 */
enum AdminHeaderItemEnum: string implements HasLabel
{
    case SitePreview = 'site_preview';

    case Search = 'search';

    case Apps = 'apps';

    #[Override]
    public function getLabel(): string
    {
        return match ($this) {
            self::SitePreview => __('capell-admin::form.header_item_site_preview'),
            self::Search => __('capell-admin::form.header_item_search'),
            self::Apps => __('capell-admin::form.header_item_apps'),
        };
    }
}
