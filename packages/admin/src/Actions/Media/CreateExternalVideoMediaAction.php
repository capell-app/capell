<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Core\Actions\Media\FetchProvidedVideoDetailsAction;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\ResolveLinkedVideoFileSize;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class CreateExternalVideoMediaAction
{
    use AsFake;
    use AsObject;

    /** Without a name the video keeps the title it has on YouTube or Vimeo, else its own number. */
    public function handle(Site $site, string $name, ExternalVideoData $video): Media
    {
        $details = FetchProvidedVideoDetailsAction::run($video);
        $name = $name !== '' ? $name : ($details->title ?? Str::headline($video->videoId));

        $media = new Media;
        $media->forceFill([
            'model_type' => $site->getMorphClass(),
            'model_id' => $site->getKey(),
            'uuid' => (string) Str::uuid(),
            'collection_name' => MediaCollectionEnum::Video->value,
            'name' => $name,
            // setExternalVideo() writes the provider's file name and type.
            'file_name' => $video->videoId,
            'mime_type' => 'video/youtube',
            'disk' => config('media-library.disk_name', 'public'),
            'conversions_disk' => config('media-library.disk_name', 'public'),
            'size' => 0,
            'manipulations' => [],
            'custom_properties' => [],
            'generated_conversions' => [],
            'responsive_images' => [],
            'order_column' => $this->nextVideoOrderForSite($site),
        ]);
        $media->setExternalVideo($video);

        if ($media->externalVideoProvider() === ExternalVideoProvider::File) {
            $media->size = resolve(ResolveLinkedVideoFileSize::class)->forMedia($media) ?? 0;
        }

        KeepVideoPictureAction::run($media, $details);
        $media->save();

        return $media;
    }

    private function nextVideoOrderForSite(Site $site): int
    {
        $max = SiteAccess::current()->query(Media::class)
            ->where('model_type', $site->getMorphClass())
            ->where('model_id', $site->getKey())
            ->where('collection_name', MediaCollectionEnum::Video->value)
            ->max('order_column');

        return (int) $max + 1;
    }
}
