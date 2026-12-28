<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Contracts\Media\MediaContract;
use Capell\Core\Models\Media;
use Capell\Frontend\Facades\Frontend;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class ResolvePublicMediaAltTextAction
{
    use AsFake;
    use AsObject;

    /**
     * The picture's own text wins, and a picture marked as decoration stays empty. The fallback, such as the heading
     * beside the picture, is for one that has no text of its own.
     */
    public function handle(MediaContract $media, ?string $fallback = null): string
    {
        $ownText = $media instanceof Media ? $media->getAltText(Frontend::language()) : $this->textOnRow($media);

        return $ownText ?? $fallback ?? $media->getName();
    }

    /** A media backend without texts per language keeps one alternative text beside the file. */
    private function textOnRow(MediaContract $media): ?string
    {
        $text = $media->getCustomProperty('alt');

        return is_string($text) && trim($text) !== '' ? $text : null;
    }
}
