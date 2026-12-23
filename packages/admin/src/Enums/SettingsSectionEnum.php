<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Support\Contracts\HasLabel;
use Override;

/** The headings on the Settings screen, in display order, for the screens that are reached from there. */
enum SettingsSectionEnum: string implements HasLabel
{
    case Content = 'content';
    case WebAddresses = 'web_addresses';
    case Languages = 'languages';
    case Extensions = 'extensions';
    case People = 'people';
    case RunningTheSite = 'running_the_site';

    /** Where a screen goes when it does not name a heading of its own. */
    public static function forNavigationGroup(?NavigationGroupEnum $group): self
    {
        return match ($group) {
            NavigationGroupEnum::Website => self::Content,
            NavigationGroupEnum::Users => self::People,
            default => self::RunningTheSite,
        };
    }

    #[Override]
    public function getLabel(): string
    {
        // Literal keys keep every heading visible to the translation drift check.
        return (string) match ($this) {
            self::Content => __('capell-admin::settings_screens.section_content'),
            self::WebAddresses => __('capell-admin::settings_screens.section_web_addresses'),
            self::Languages => __('capell-admin::settings_screens.section_languages'),
            self::Extensions => __('capell-admin::settings_screens.section_extensions'),
            self::People => __('capell-admin::settings_screens.section_people'),
            self::RunningTheSite => __('capell-admin::settings_screens.section_running_the_site'),
        };
    }
}
