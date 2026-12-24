<?php

declare(strict_types=1);

namespace Capell\Core\Support\PageTree;

use Aimeos\Nestedset\AncestorsRelation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Override;

/** The pages above a page, matched through each page's own parent instead of the tree numbers. */
final class PageAncestorsRelation extends AncestorsRelation
{
    use FollowsPageParents;

    /** @param  array<int, Model>  $models */
    #[Override]
    public function addEagerConstraints(array $models): void
    {
        $this->query->whereAbove($this->keysOf($models))->defaultOrder();
    }

    /**
     * @param  array<int, Model>  $models
     * @param  Collection<int, Model>  $results
     * @param  string  $relation
     * @return array<int, Model>
     */
    #[Override]
    public function match(array $models, Collection $results, $relation): array
    {
        $byId = $results->keyBy(static fn (Model $page): int => (int) $page->getKey())->all();
        $this->startWalking($models, $byId);

        foreach ($models as $model) {
            $above = [];

            foreach ($this->parentsAbove($model, $byId) as $id) {
                if (isset($byId[$id])) {
                    array_unshift($above, $byId[$id]);
                }
            }

            $model->setRelation($relation, $this->related->newCollection($above));
        }

        return $models;
    }
}
