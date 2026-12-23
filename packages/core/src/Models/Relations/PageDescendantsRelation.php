<?php

declare(strict_types=1);

namespace Capell\Core\Models\Relations;

use Aimeos\Nestedset\DescendantsRelation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Override;

/** The pages beneath a page, matched through each page's own parent instead of the tree numbers. */
final class PageDescendantsRelation extends DescendantsRelation
{
    use FollowsPageParents;

    /** @param  array<int, Model>  $models */
    #[Override]
    public function addEagerConstraints(array $models): void
    {
        $this->query->whereBeneath($this->keysOf($models));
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
        $beneath = [];

        foreach ($results as $page) {
            foreach ($this->parentsAbove($page, $byId) as $id) {
                $beneath[$id][] = $page;
            }
        }

        foreach ($models as $model) {
            $model->setRelation($relation, $this->related->newCollection($beneath[(int) $model->getKey()] ?? []));
        }

        return $models;
    }
}
