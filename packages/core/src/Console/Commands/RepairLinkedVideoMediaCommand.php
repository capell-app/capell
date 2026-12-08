<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Enums\Media\ExternalVideoProvider;
use Capell\Core\Models\Media;
use Capell\Core\Support\Media\ResolveLinkedVideoFileSize;
use Illuminate\Console\Command;

/**
 * Linked videos were once all stored as YouTube bookkeeping (MIME type
 * `video/youtube`, a `<id>.youtube` file name and size 0), even when the link
 * pointed at a video file. This command rewrites those columns from the
 * provider recorded in the video source, and fills in the size of file links
 * served from the public directory. The video source itself is never changed,
 * so public pages render exactly as before.
 *
 * It only reports unless --apply is given, and running it twice changes nothing.
 */
final class RepairLinkedVideoMediaCommand extends Command
{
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

            $before = ['mime_type' => $media->mime_type, 'file_name' => $media->file_name, 'size' => (int) $media->size];
            $media->setExternalVideo($video);

            if ($media->externalVideoProvider() === ExternalVideoProvider::File) {
                $media->size = $sizes->forMedia($media) ?? (int) $media->size;
            }

            if (! $media->isDirty(['mime_type', 'file_name', 'size'])) {
                continue;
            }

            $changed++;
            $this->line(sprintf(
                '  - #%d %s: %s, %s, %d bytes -> %s, %s, %d bytes',
                $media->getKey(),
                $media->name,
                (string) $before['mime_type'],
                (string) $before['file_name'],
                $before['size'],
                (string) $media->mime_type,
                (string) $media->file_name,
                (int) $media->size,
            ));

            if ($apply) {
                $media->saveQuietly();
            }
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
