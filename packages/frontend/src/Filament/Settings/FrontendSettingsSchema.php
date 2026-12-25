<?php

declare(strict_types=1);

namespace Capell\Frontend\Filament\Settings;

use Capell\Core\Contracts\SettingsSchema;
use Capell\Frontend\Enums\VisitorLanguageDetection;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class FrontendSettingsSchema implements SettingsSchema
{
    public static function make(Schema $schema): array
    {
        return [
            Section::make(__('capell-frontend::form.languages'))
                ->columnSpanFull()
                ->description(__('capell-frontend::form.languages_info'))
                ->schema([
                    Select::make('visitor_language_detection')
                        ->label(__('capell-frontend::form.visitor_language_detection'))
                        ->helperText(__('capell-frontend::form.visitor_language_detection_helper'))
                        ->options(VisitorLanguageDetection::options())
                        ->default(VisitorLanguageDetection::Off->value)
                        ->selectablePlaceholder(false)
                        ->required(),
                ]),
            // The admin Settings screen treats a section keyed "advanced" as its Advanced section.
            Section::make(__('capell-frontend::form.advanced'))
                ->key('advanced', isInheritable: false)
                ->description(__('capell-frontend::form.advanced_description'))
                ->columnSpanFull()
                ->collapsed()
                ->schema([
                    Checkbox::make('minify_html')
                        ->label(__('capell-frontend::form.minify_html'))
                        ->helperText(__('capell-frontend::form.minify_html_helper')),
                ]),
        ];
    }
}
