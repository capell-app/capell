<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Media;

use Capell\Core\Models\Media;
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

        Media::onlyTrashed()
            ->whereIn($media->qualifyColumn('model_type'), MediaUse::morphTypes($owner))
            ->whereExists((clone $deletedOwners)
                ->selectRaw('1')
                ->whereNotNull($owner->qualifyColumn('deleted_at'))
                ->whereColumn($owner->getQualifiedKeyName(), $media->qualifyColumn('model_id'))
                ->whereColumn($owner->qualifyColumn('deleted_at'), '<=', $media->qualifyColumn('deleted_at'))
                ->toBase())
            ->get()
            ->each(static fn (Media $file): bool => (bool) $file->restore());
    }
}
