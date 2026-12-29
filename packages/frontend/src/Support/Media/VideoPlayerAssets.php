<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Media;

use RuntimeException;

/**
 * The script and stylesheet of the video player, each at an address that names its content, so a
 * browser or CDN can keep it for as long as it is unchanged. They load only on pages with a video.
 */
final readonly class VideoPlayerAssets
{
    public const string Script = 'script';

    public const string Style = 'style';

    private const array Files = [
        self::Script => '/resources/js/video-player.js',
        self::Style => '/resources/css/video-player.css',
    ];

    /** @var array<string, string> The packaged files never change while the process runs, so they are read once. */
    private array $contents;

    public function __construct()
    {
        $this->contents = array_map($this->read(...), self::Files);
    }

    public function contents(string $asset): string
    {
        return $this->contents[$asset];
    }

    public function version(string $asset): string
    {
        return substr(hash('sha256', $this->contents($asset)), 0, 16);
    }

    /** Relative, so it follows the site's own host. */
    public function url(string $asset): string
    {
        return route('capell-frontend.video-player', ['asset' => $asset, 'v' => $this->version($asset)], absolute: false);
    }

    private function read(string $file): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . $file);

        throw_if(! is_string($contents) || $contents === '', RuntimeException::class, 'A file of the Capell video player is missing from the Frontend package.');

        return $contents;
    }
}
