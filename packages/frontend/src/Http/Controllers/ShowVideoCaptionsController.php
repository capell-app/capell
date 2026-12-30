<?php

declare(strict_types=1);

namespace Capell\Frontend\Http\Controllers;

use Capell\Core\Data\Media\VideoCaptionsData;
use Capell\Core\Models\Media;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Serves a video's captions in one language. They were read line by line and written out again when
 * they were uploaded, and are sent as plain captions a browser may not read as anything else.
 */
final readonly class ShowVideoCaptionsController
{
    public function __invoke(Request $request, string $video, string $language): Response
    {
        $media = Media::query()->where('uuid', $video)->with('translations.language')->first();
        $captions = $media instanceof Media && $media->isVideo() ? $media->videoWords($language)?->captions : null;

        abort_unless($captions instanceof VideoCaptionsData, Response::HTTP_NOT_FOUND);

        return response($captions->vtt, Response::HTTP_OK, [
            'Content-Type' => 'text/vtt; charset=UTF-8',
            'Cache-Control' => $request->query('v') === $captions->version() ? 'public, max-age=31536000, immutable' : 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
