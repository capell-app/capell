<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Unit\Filament\Components\Tables\Columns\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/** Has only the media library's own contract, as an article does. A page also carries Capell's. */
final class MediaLibraryImageColumnLibraryOwner extends Model implements HasMedia
{
    /** @use HasFactory<Factory<MediaLibraryImageColumnLibraryOwner>> */
    use HasFactory;

    use InteractsWithMedia;

    public function getFirstMediaUrl(string $collectionName = 'default', string $conversionName = ''): string
    {
        return '/pictures/kitchen.jpg';
    }
}
