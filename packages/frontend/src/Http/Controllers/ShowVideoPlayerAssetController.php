<?php

declare(strict_types=1);

namespace Capell\Frontend\Http\Controllers;

use Capell\Frontend\Support\Media\VideoPlayerAssets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Serves the video player's script and stylesheet from this site, outside the session middleware,
 * so a CDN can keep them. Only the address naming the current content is kept; any other version
 * is sent to the current one.
 */
final readonly class ShowVideoPlayerAssetController
{
    public function __construct(private VideoPlayerAssets $assets) {}

    public function __invoke(Request $request, string $asset): Response|RedirectResponse
    {
        if ($request->query('v') !== $this->assets->version($asset)) {
            return redirect($this->assets->url($asset), Response::HTTP_FOUND)
                ->header('Cache-Control', 'no-store');
        }

        return response($this->assets->contents($asset), Response::HTTP_OK, [
            'Content-Type' => ($asset === VideoPlayerAssets::Style ? 'text/css' : 'text/javascript') . '; charset=UTF-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
