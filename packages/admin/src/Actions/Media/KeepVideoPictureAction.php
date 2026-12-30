<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Media;

use Capell\Core\Actions\Media\StoreVideoPosterAction;
use Capell\Core\Data\Media\ProvidedVideoDetailsData;
use Capell\Core\Models\Media;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Notes the length YouTube or Vimeo gave for a video and puts its picture on our own storage. A picture that cannot be
 * used leaves the video without one; somebody can choose a picture later. The caller saves.
 */
final class KeepVideoPictureAction
{
    use AsFake;
    use AsObject;

    public function handle(Media $media, ProvidedVideoDetailsData $details): void
    {
        if ($details->length !== null) {
            $media->setVideoLength($details->length);
        }

        if ($details->picture === null) {
            return;
        }

        try {
            StoreVideoPosterAction::run($media, $details->picture);
        } catch (RuntimeException $runtimeException) {
            report($runtimeException);
        }
    }
}
