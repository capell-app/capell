<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Settings;

use Filament\Schemas\Components\Section;

/**
 * The collapsed "Advanced" section that closes a settings tab. It holds the
 * settings most sites never change, so the tab opens on the ones that matter.
 */
final class AdvancedSettingsSection
{
    /**
     * @param  array<int, mixed>  $components
     */
    public static function make(array $components): Section
    {
        return Section::make(__('capell-admin::form.settings_advanced'))
            // Not inherited, so the fields inside keep their own keys and state paths.
            ->key('advanced', isInheritable: false)
            ->description(__('capell-admin::form.settings_advanced_description'))
            ->columnSpanFull()
            ->collapsed()
            ->schema($components);
    }

    public static function isAdvanced(mixed $component): bool
    {
        return $component instanceof Section && $component->getKey(isAbsolute: false) === 'advanced';
    }
}
