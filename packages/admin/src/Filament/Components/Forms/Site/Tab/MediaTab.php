<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Site\Tab;

use Capell\Admin\Filament\Components\Forms\ImageIconUpload;
use Capell\Admin\Filament\Components\Forms\Site\SitePicture;
use Capell\Admin\Filament\Components\Forms\Site\StandardVideoSchema;
use Capell\Core\Enums\MediaCollectionEnum;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs\Tab;

class MediaTab
{
    public static function make(): Tab
    {
        return Tab::make(__('capell-admin::tab.media'))
            ->icon('heroicon-o-photo')
            ->columns()
            ->statePath('meta')
            ->schema([
                SitePicture::make(MediaCollectionEnum::Image, (string) __('capell-admin::form.image'), (string) __('capell-admin::generic.showcase_image')),

                Fieldset::make(__('capell-admin::form.logo'))
                    ->columns()
                    ->schema([
                        SitePicture::make(MediaCollectionEnum::Logo, (string) __('capell-admin::form.logo')),
                        SitePicture::make(MediaCollectionEnum::LogoInverted, (string) __('capell-admin::form.logo_inverted'), (string) __('capell-admin::generic.hint_inverted_image')),
                    ]),

                Grid::make()
                    ->schema([
                        ImageIconUpload::make('icon')
                            ->label(__('capell-admin::form.icon'))
                            ->disk('public')
                            ->directory('site'),
                        ImageIconUpload::make('favicon')
                            ->label(__('capell-admin::form.favicon'))
                            ->disk('public')
                            ->directory('site'),
                    ]),

                StandardVideoSchema::make(),
            ]);
    }
}
