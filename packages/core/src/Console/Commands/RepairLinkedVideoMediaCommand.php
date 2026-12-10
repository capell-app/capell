<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Models\Media;
use Capell\Core\Support\Media\ResolveLinkedVideoFileSize;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Linked videos were once all stored as YouTube bookkeeping (MIME type
 * `video/youtube`, a `<id>.youtube` file name and size 0), even when the link
 * pointed at a video file. This command rewrites those columns from the
 * provider recorded in the video source, and fills in the size of file links
 * served from the public directory. Only those three columns are written: the
 * video source and the collection are never changed, so public pages render
 * exactly as before. Each correction is logged.
 *
 * It only reports unless --apply is given, and running it twice changes nothing.
 */
final class RepairLinkedVideoMediaCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'capell:media:repair-video-links
        {--apply : Save the corrections instead of only listing them}';

    protected $description = 'Correct the file type, file name and size of linked video media items.';

    public function handle(ResolveLinkedVideoFileSize $sizes): int
    {
        $apply = (bool) $this->option('apply');
        $changed = 0;

        foreach (Media::withTrashed()->orderBy('id')->lazyById(200) as $media) {
            $video = $media->externalVideo();

            if (! $video instanceof ExternalVideoData) {
                continue;
            }

            if (! ExternalVideoProvider::fromStored($video->provider) instanceof ExternalVideoProvider) {
                continue;
            }

            $before = ['mime_type' => (string) $media->mime_type, 'file_name' => (string) $media->file_name, 'size' => (int) $media->size];

            // Work out the corrected values on a copy, so nothing else that
            // setExternalVideo() touches (the stored source, the collection)
            // can be written back.
            $corrected = (clone $media)->setExternalVideo($video);
            $after = [
                'mime_type' => (string) $corrected->mime_type,
                'file_name' => (string) $corrected->file_name,
                'size' => $corrected->externalVideoProvider() === ExternalVideoProvider::File
                    ? ($sizes->forMedia($corrected) ?? (int) $corrected->size)
                    : (int) $corrected->size,
            ];

            if ($after === $before) {
                continue;
            }

            $changed++;
            $this->line(sprintf(
                '  - #%d %s: %s, %s, %d bytes -> %s, %s, %d bytes',
                $media->getKey(),
                $media->name,
                $before['mime_type'],
                $before['file_name'],
                $before['size'],
                $after['mime_type'],
                $after['file_name'],
                $after['size'],
            ));

            if (! $apply) {
                continue;
            }

            Media::withTrashed()->whereKey($media->getKey())->toBase()->update($after);
            Log::info('Corrected linked video media item.', [
                'media_id' => $media->getKey(),
                'before' => $before,
                'after' => $after,
            ]);
        }

        if ($changed === 0) {
            $this->info('Every linked video media item already has the right file type, file name and size.');

            return self::SUCCESS;
        }

        $this->info($apply
            ? sprintf('Corrected %d linked video media item(s).', $changed)
            : sprintf('%d linked video media item(s) need correcting. Run again with --apply to save the changes.', $changed));

        return self::SUCCESS;
    }
}
