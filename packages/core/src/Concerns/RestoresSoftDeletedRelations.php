<?php

declare(strict_types=1);

namespace Capell\Core\Concerns;

use Capell\Core\Actions\Media\RestoreMediaWithOwnerAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;

trait RestoresSoftDeletedRelations
{
    /**
     * @param  list<string>  $relations
     */
    protected function restoreSoftDeletedRelations(Model $model, array $relations): void
    {
        foreach ($relations as $relation) {
            $this->restoreSoftDeletedRelation($model, $relation);
        }
    }

    protected function restoreSoftDeletedRelation(Model $model, string $relation): void
    {
        if (! method_exists($model, $relation)) {
            return;
        }

        $relatedRelation = $model->{$relation}();

        if (! $relatedRelation instanceof Relation) {
            return;
        }

        $related = $relatedRelation->getRelated();

        if (! in_array(SoftDeletes::class, class_uses_recursive($related), true)) {
            return;
        }

        $this->restoreMediaOf($relatedRelation->onlyTrashed()->getQuery());
        $relatedRelation->onlyTrashed()->restore();
    }

    /**
     * Restoring by query raises no model events, so files that went to the trash meanwhile are brought back here.
     *
     * @param  Builder<covariant Model>  $trashed
     */
    protected function restoreMediaOf(Builder $trashed): void
    {
        if (in_array(HasCapellMedia::class, class_uses_recursive($trashed->getModel()), true)) {
            RestoreMediaWithOwnerAction::run($trashed);
        }
    }
}
