<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Models\Media;
use Capell\Core\Observers\VideoPosterObserver;
use Capell\Core\Support\Media\MediaLinkedInText;
use Capell\Core\Support\Media\MediaUse;
use Illuminate\Console\Command;

/**
 * Reclaims storage by force-deleting Media rows that have been soft-deleted
 * for longer than the retention window (default 30 days). A file that is
 * still needed stays: content points at it, its address is pasted into stored
 * text, or it waits in the bin with the page it belongs to.
 *
 * Scheduled by the admin package's content-retention schedule. Pass
 * --pretend to log what would be purged without touching disk.
 */
final class PurgeSoftDeletedMediaCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'capell:purge-soft-deleted-media
        {--days=30 : Retention window in days}
        {--pretend : Report rows that would be purged without deleting}';

    protected $description = 'Force-delete media that has been soft-deleted longer than the retention window.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $pretend = (bool) $this->option('pretend');

        $cutoff = now()->subDays($days);

        $media = Media::onlyTrashed()->where('deleted_at', '<=', $cutoff)->get()
            ->reject(static fn (Media $media): bool => MediaUse::isNeededInTrash($media));
        $media = $media->except(MediaLinkedInText::keysAmong($media, $unreadable));

        if ($unreadable !== null) {
            $this->warn(sprintf('The table "%s" could not be read, so every file is kept.', $unreadable));
        }

        $count = $media->count();

        if ($count === 0) {
            $this->info(sprintf('No media older than %d day(s) to purge.', $days));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            '%s %d media row(s) soft-deleted before %s.',
            $pretend ? 'Would purge' : 'Purging',
            $count,
            $cutoff->toDateTimeString(),
        ));

        if ($pretend) {
            $media->each(function (Media $media): void {
                $this->line(sprintf('  - DRY #%d %s (deleted_at=%s)', $media->id, $media->file_name, $media->deleted_at));
            });

            return self::SUCCESS;
        }

        $left = VideoPosterObserver::purge($media);

        if ($left > 0) {
            $this->warn(sprintf('%d media row(s) stay, because the picture of the video could not be removed from storage. The next run tries again.', $left));
        }

        $this->info(sprintf('Purged %d media row(s).', $count - $left));

        return self::SUCCESS;
    }
}
