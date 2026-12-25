<?php

declare(strict_types=1);

namespace Capell\Core\Actions\PageDrafts;

use Capell\Core\Models\PageDraft;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** Deletes the drafts of pages that were deleted for good. A draft never gets too old, and one of a page in the bin waits with it. */
final class PrunePageDraftsAction
{
    use AsFake;
    use AsObject;

    public function handle(): int
    {
        $deleted = 0;

        foreach (PageDraft::query()->distinct()->pluck('record_type') as $type) {
            $class = Relation::getMorphedModel($type) ?? $type;

            // The package may be switched off for now, and its records are still there.
            if (! is_a($class, Model::class, true)) {
                continue;
            }

            $model = new $class;

            // A draft names its record by number. PostgreSQL refuses to compare that with any other kind of key.
            if ($model->getKeyType() !== 'int') {
                continue;
            }

            PageDraft::query()
                ->where('record_type', $type)
                ->whereNotIn('record_id', $model->newQueryWithoutScopes()->select($model->getQualifiedKeyName()))
                ->eachById(function (PageDraft $draft) use (&$deleted): void {
                    $draft->delete();
                    $deleted++;
                });
        }

        return $deleted;
    }
}
