<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Site;

use Capell\Admin\Filament\Components\Forms\ImageSourcePicker;
use Capell\Core\Enums\ImageSourceType;
use Capell\Core\Enums\MediaCollectionEnum;

/** A picture of the site itself, such as its logo, chosen from the site's pictures in Media. Stands inside `meta`. */
final class SitePicture
{
    public static function make(MediaCollectionEnum $place, string $label, ?string $help = null): ImageSourcePicker
    {
        return ImageSourcePicker::make($place->value)
            ->sourceStatePath($place->value . '_source')
            ->allowedSources(ImageSourceType::Media)
            ->choosesFromMedia()
            ->compact()
            ->pictureLabel($label)
            ->pictureHelp($help)
            // Two stand side by side where the screen has room.
            ->columnSpan(1);
    }
}
