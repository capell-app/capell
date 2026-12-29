<?php

declare(strict_types=1);

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Media\VimeoVideoUrl;

it('detects the provider of a pasted video link', function (string $url, ?string $provider): void {
    expect(ExternalVideoUrl::parse($url)?->provider)->toBe($provider);
})->with([
    'YouTube short link' => ['https://youtu.be/FgalLC99jzY', 'youtube'],
    'site-relative mp4' => ['/_capell/marketing/page-videos/tour/tour.mp4', 'file'],
    'remote webm' => ['https://videos.example.com/launch.webm', 'file'],
    'Vimeo video' => ['https://vimeo.com/76979871', 'vimeo'],
    'Vimeo video in a channel' => ['https://vimeo.com/channels/staffpicks/76979871', 'vimeo'],
    'Vimeo player' => ['https://player.vimeo.com/video/76979871?h=8272103f6e', 'vimeo'],
    'Vimeo person' => ['https://vimeo.com/staff', null],
    'another host with Vimeo in it' => ['https://vimeo.com.evil.example/76979871', null],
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

it('keeps the code that opens an unlisted Vimeo video', function (string $url): void {
    $video = expectPresent(ExternalVideoUrl::parse($url));

    expect($video->videoId)->toBe('76979871')
        ->and($video->embedUrl)->toStartWith('https://player.vimeo.com/video/76979871?')->toContain('h=8272103f6e')
        ->and(VimeoVideoUrl::watchUrl($video))->toBe('https://vimeo.com/76979871/8272103f6e')
        ->and(ExternalVideoData::fromArray($video->toArray()))->toEqual($video);
})->with(['https://vimeo.com/76979871/8272103f6e', 'https://player.vimeo.com/video/76979871?h=8272103f6e&autoplay=1']);
