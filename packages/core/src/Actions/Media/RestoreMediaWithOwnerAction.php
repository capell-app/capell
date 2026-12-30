<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Media;

use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\MediaRestoredWithOwner;
use Capell\Core\Support\Media\MediaUse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Brings back the files that were moved to the trash while the record they belong to was in the bin.
 *
 * A file an editor removed before the record was deleted stays in the trash. Run it before the record itself comes
 * back, while the time it was deleted is still stored.
 */
final class RestoreMediaWithOwnerAction
{
    use AsFake;
    use AsObject;

    /** @param  Builder<covariant Model>  $deletedOwners  records in the bin that are about to come back */
    public function handle(Builder $deletedOwners): void
    {
        $owner = $deletedOwners->getModel();
        $media = new Media;

        $files = Media::onlyTrashed()
            ->whereIn($media->qualifyColumn('model_type'), MediaUse::morphTypes($owner))
            // A site's library is not part of the site: a file removed from it stays removed.
            ->when($owner instanceof Site, fn (Builder $query): Builder => $query
                ->whereNotIn($media->qualifyColumn('collection_name'), MediaUse::LIBRARY_COLLECTIONS))
            ->whereExists((clone $deletedOwners)
                ->selectRaw('1')
                ->whereNotNull($owner->qualifyColumn('deleted_at'))
                ->whereColumn($owner->getQualifiedKeyName(), $media->qualifyColumn('model_id'))
                ->whereColumn($owner->qualifyColumn('deleted_at'), '<=', $media->qualifyColumn('deleted_at'))
                ->toBase())
            ->get()
            ->filter(static fn (Media $file): bool => (bool) $file->restore());

        // Counted at once, because the message about the restore is written before the commit. One that is undone brings nothing back.
        $count = $files->count();
        resolve(MediaRestoredWithOwner::class)->add($count);
        $media->getConnection()->afterRollBack(static fn () => resolve(MediaRestoredWithOwner::class)->add(-$count));
    }
}
