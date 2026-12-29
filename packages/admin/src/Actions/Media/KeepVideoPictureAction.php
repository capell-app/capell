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
 * Puts the picture YouTube or Vimeo gave for a video on our own storage. A picture that cannot be
 * used leaves the video without one; somebody can choose a picture later. The caller saves.
 */
final class KeepVideoPictureAction
{
    use AsFake;
    use AsObject;

    public function handle(Media $media, ProvidedVideoDetailsData $details): void
    {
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
