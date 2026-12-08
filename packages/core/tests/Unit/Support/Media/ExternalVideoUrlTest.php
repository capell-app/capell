<?php

declare(strict_types=1);

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Support\Media\ExternalVideoUrl;

it('detects the provider of a pasted video link', function (string $url, ?string $provider): void {
    expect(ExternalVideoUrl::parse($url)?->provider)->toBe($provider);
})->with([
    'YouTube short link' => ['https://youtu.be/FgalLC99jzY', 'youtube'],
    'site-relative mp4' => ['/_capell/marketing/page-videos/tour/tour.mp4', 'file'],
    'remote webm' => ['https://videos.example.com/launch.webm', 'file'],
    'web page' => ['https://example.com/page.html', null],
    'protocol-relative file' => ['//evil.example/clip.mp4', null],
    'script scheme' => ['javascript:alert(1)//x.mp4', null],
    'parent directory' => ['/videos/../secret.mp4', null],
]);

it('rebuilds a stored legacy local source as a file link without changing its provider value', function (): void {
    $stored = ExternalVideoData::fromArray([
        'provider' => 'local',
        'video_id' => 'capell-visual-overview',
        'url' => '/videos/capell-visual-overview.mp4',
        'embed_url' => '/videos/capell-visual-overview.mp4',
        'thumbnail_url' => '/videos/poster.jpg',
    ]);

    expect($stored?->provider)->toBe('local')
        ->and(ExternalVideoUrl::canonical(expectPresent($stored))?->provider)->toBe('file');
});
