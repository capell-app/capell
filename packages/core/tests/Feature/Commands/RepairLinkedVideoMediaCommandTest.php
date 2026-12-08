<?php

declare(strict_types=1);

use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/** A file link stored the way the YouTube-only code used to store every video. */
function legacyFileVideoMedia(Site $site, string $url): Media
{
    $media = new Media;
    $media->forceFill([
        'model_type' => $site->getMorphClass(),
        'model_id' => $site->getKey(),
        'uuid' => (string) Str::uuid(),
        'collection_name' => MediaCollectionEnum::Video->value,
        'name' => 'Capell visual overview',
        'file_name' => 'capell-visual-overview.youtube',
        'mime_type' => 'video/youtube',
        'disk' => 'public',
        'conversions_disk' => 'public',
        'size' => 0,
        'manipulations' => [],
        'custom_properties' => ['capell' => ['video' => [
            'provider' => 'local',
            'video_id' => 'capell-visual-overview',
            'url' => $url,
            'embed_url' => $url,
            'thumbnail_url' => '/videos/capell-visual-overview-poster.jpg',
        ]]],
        'generated_conversions' => [],
        'responsive_images' => [],
        'order_column' => 1,
    ])->save();

    return $media;
}

it('lists linked videos stored as YouTube without changing them unless asked, then corrects them once', function (): void {
    $directory = public_path('capell-repair-videos');
    File::ensureDirectoryExists($directory);
    File::put($directory . '/capell-visual-overview.mp4', str_repeat('v', 4096));

    try {
        $media = legacyFileVideoMedia(Site::factory()->createOne(), '/capell-repair-videos/capell-visual-overview.mp4');
        $source = $media->custom_properties;

        artisanCommand('capell:media:repair-video-links')
            ->expectsOutputToContain('1 linked video media item(s) need correcting')
            ->assertSuccessful();

        expect($media->refresh()->mime_type)->toBe('video/youtube');

        artisanCommand('capell:media:repair-video-links', ['--apply' => true])
            ->expectsOutputToContain('Corrected 1 linked video media item(s).')
            ->assertSuccessful();

        $media->refresh();
        expect($media->mime_type)->toBe('video/mp4')
            ->and($media->file_name)->toBe('capell-visual-overview.mp4')
            ->and($media->size)->toBe(4096)
            // The stored source, which public themes render from, is untouched.
            ->and($media->custom_properties)->toBe($source);

        artisanCommand('capell:media:repair-video-links', ['--apply' => true])
            ->expectsOutputToContain('already has the right file type')
            ->assertSuccessful();
    } finally {
        File::deleteDirectory($directory);
    }
});
