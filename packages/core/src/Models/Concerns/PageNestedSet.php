<?php

declare(strict_types=1);

namespace Capell\Core\Models\Concerns;

use Aimeos\Nestedset\AncestorsRelation;
use Aimeos\Nestedset\DescendantsRelation;
use Aimeos\Nestedset\QueryBuilder;
use Capell\Core\Actions\PageTree\RepairPageTreeAction;
use Capell\Core\Actions\RecordPageDeletionCascadeAction;
use Capell\Core\Exceptions\PageTreeOutOfStepException;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageAncestorsRelation;
use Capell\Core\Support\PageTree\PageDescendantsRelation;
use Capell\Core\Support\PageTree\PageFamily;
use Capell\Core\Support\PageTree\PageQueryBuilder;
use Capell\Core\Support\PageTree\PageTreeLock;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as BaseBuilder;
use LogicException;
use Throwable;

/**
 * Keeps the page tree right when several people change pages at once, and keeps every write to a page's
 * relatives inside its own site. `parent_id` says where a page belongs; the tree numbers only follow it.
 *
 * @mixin Page
 */
trait PageNestedSet
{
    public static function bootNodeTrait(): void
    {
        // The insert or update gives the page its place in the tree, so that a save with its events turned off gets one too.

        static::deleting(static function (Page $model): void {
            if ($model->deletingAsDescendant) {
                return;
            }

            if (! static::usesSoftDelete() || $model->isForceDeleting()) {
                $model->refreshNode();
            }

            $model->deleteDescendants();
        });

        // RestorePageCascadeRecordsAction owns restoration through recorded membership.
        // Omit the unused timestamp restore hooks: their mutable-only state rejects immutable dates.
        // Keep this boot method on a trait to preserve listener order relative to the other model hooks.
    }

    /**
     * A new or moved page takes its place under the tree lock, which is held until the change is
     * committed. Every other save goes straight through and waits for nobody.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if ($this->exists && $this->pending === []) {
            return parent::save($options);
        }

        $pending = $this->pending;

        try {
            return PageTreeLock::run($this->getConnection(), fn (): bool => parent::save($options));
        } catch (Throwable $throwable) {
            $this->pending = $pending;

            throw $throwable;
        }
    }

    /**
     * @param  BaseBuilder  $query
     * @return PageQueryBuilder<Model>
     */
    public function newEloquentBuilder($query): PageQueryBuilder
    {
        return new PageQueryBuilder($query);
    }

    public function ancestors(): AncestorsRelation
    {
        return new PageAncestorsRelation($this->newQuery(), $this);
    }

    public function descendants(): DescendantsRelation
    {
        return new PageDescendantsRelation($this->newQuery(), $this);
    }

    public function isDescendantOf(self $other): bool
    {
        return in_array((int) $other->getKey(), PageFamily::ancestorIds($this, lock: PageTreeLock::isHeld($this->getConnection())), true);
    }

    public function isSelfOrDescendantOf(self $other): bool
    {
        if ($this->is($other)) {
            return true;
        }

        return (bool) $this->isDescendantOf($other);
    }

    /**
     * A page a scope hides, such as a draft, has its place in the tree too, so every place is counted.
     *
     * @return PageQueryBuilder<Page>
     */
    public function newNestedSetQuery(?string $table = null): PageQueryBuilder
    {
        $query = $this->newQueryWithoutScopes();
        throw_unless($query instanceof PageQueryBuilder, LogicException::class, 'Pages need the page query builder.');

        return $query;
    }

    public function refreshNode(): void
    {
        if (! $this->exists) {
            return;
        }

        $query = $this->newNestedSetQuery();
        $this->attributes = array_merge($this->attributes, $this->currentRead($query)->getNodeData($this->getKey()));

        foreach (['ancestors', 'descendants', 'siblings', 'children'] as $relation) {
            $this->unsetRelation($relation);
        }
    }

    /**
     * Setting the parent a page already has leaves it where it is. The library would move it to the end,
     * so saving a page's form would reorder the pages and make everybody else wait.
     */
    protected function setParentIdAttribute(int|string|null $value): self
    {
        $value = is_numeric($value) && (int) $value !== 0 ? (int) $value : null;
        $saved = $this->getRawOriginal('parent_id');

        if ($this->exists && array_key_exists('parent_id', $this->getRawOriginal()) && $value === ($saved === null ? null : (int) $saved)) {
            if ($this->pending !== []) {
                // Choosing the other parent marked the page's place as changed.
                $this->original = [...$this->original, ...array_intersect_key($this->attributes, array_flip(['_lft', '_rgt']))];
                $this->attributes = [...$this->attributes, ...array_intersect_key($this->original, ['depth' => true])];
                $this->pending = [];
            }

            return $this->setParentId($value);
        }

        if ($value === null) {
            return $this->makeRoot();
        }

        // The parent is looked up when the page is saved: its other attributes may not be filled in yet.
        return $this->setParentId($value)->setNodeAction('appendToParentId', $value);
    }

    /** @param  Builder<static>  $query */
    protected function performInsert(Builder $query): bool
    {
        return $this->writeWithPlace(fn (): bool => parent::performInsert($query), $this->closeRoom(...));
    }

    /** @param  Builder<static>  $query */
    protected function performUpdate(Builder $query): bool
    {
        if ($this->pending === []) {
            return parent::performUpdate($query);
        }

        return $this->writeWithPlace(fn (): bool => parent::performUpdate($query), fn (): mixed => RepairPageTreeAction::run($this->getConnection()));
    }

    protected function getLowerBound(): int
    {
        return (int) $this->currentRead($this->newNestedSetQuery())->toBase()->orderByDesc($this->getRgtName())->limit(1)->value($this->getRgtName());
    }

    protected function actionAppendToParentId(int|string $parentId): bool
    {
        $parent = $this->currentRead($this->newScopedQuery())->findOrFail($parentId);
        throw_unless($parent instanceof Page, LogicException::class, 'A page can only be placed beneath a page.');

        $this->assertNodeExists($parent)->assertNotDescendant($parent);
        $this->setParent($parent)->dirtyBounds();

        return $this->actionAppendOrPrepend($parent);
    }

    protected function actionBeforeOrAfter(self $node, bool $after = false): bool
    {
        $node->refreshNode();
        $node->original['parent_id'] = $node->attributes['parent_id'] = $node->storedParentId();
        $this->setParentId($node->attributes['parent_id']);

        return $this->insertAt($after ? (int) $node->getRgt() + 1 : (int) $node->getLft(), $node->getDepth());
    }

    protected function deleteDescendants(): void
    {
        if (! $this->isForceDeleting() && ! $this->trashed()) {
            RecordPageDeletionCascadeAction::run($this);
        }

        $forceDeleting = $this->isForceDeleting();
        // Children before their parents, as the database may require it.
        $ids = array_reverse(PageFamily::descendantIds($this, lock: true));

        foreach (array_chunk($ids, 200) as $chunk) {
            $pages = $this->newQuery()->when($forceDeleting, static fn (Builder $query): Builder => $query->withTrashed())->whereKey($chunk)->lockForUpdate()->get()->keyBy($this->getKeyName());

            foreach ($chunk as $id) {
                $page = $pages->get($id);

                if (! $page instanceof Page) {
                    continue;
                }

                $page->deletingAsDescendant = true;
                $forceDeleting ? $page->forceDelete() : $page->delete();
            }
        }

        if ($forceDeleting) {
            $this->closeRoom();
            // In case the page is saved again after it was deleted.
            $this->makeRoot();
        }
    }

    /**
     * The page takes its place once the listeners asked before a save have agreed. One asked later can
     * still refuse. What that listener wrote stays, and the place is given back.
     *
     * @param  Closure(): bool  $write
     * @param  Closure(): mixed  $giveBack
     */
    private function writeWithPlace(Closure $write, Closure $giveBack): bool
    {
        return PageTreeLock::run($this->getConnection(), function () use ($write, $giveBack): bool {
            $pending = $this->pending;
            $this->takePlaceInTree();

            if ($write()) {
                return true;
            }

            $giveBack();
            $this->pending = $pending;

            return false;
        });
    }

    private function takePlaceInTree(): void
    {
        if ($this->pending === []) {
            $this->makeRoot();
        }

        $pending = $this->pending;

        if ($this->exists) {
            // Somebody else may have moved the page since it was read. The parent chosen here is then a change again.
            $this->original['parent_id'] = $this->storedParentId();
        }

        try {
            $this->callPendingAction();
        } catch (PageTreeOutOfStepException) {
            // The page cannot be moved from a place it does not have, so put the tree right and move it then.
            RepairPageTreeAction::run($this->getConnection());
            $this->pending = $pending;
            $this->callPendingAction();
        }
    }

    private function storedParentId(): ?int
    {
        $parentId = $this->currentRead($this->newNestedSetQuery())->toBase()->where('id', $this->getKey())->value('parent_id');

        return $parentId === null ? null : (int) $parentId;
    }

    /** Close the room a page had, unless the tree also placed a page there that is staying. */
    private function closeRoom(): void
    {
        [$left, $right] = [(int) $this->getLft(), (int) $this->getRgt()];
        $range = [$left, $right];
        $others = $this->newNestedSetQuery();

        if ($this->exists) {
            $others->whereKeyNot($this->getKey());
        }

        $occupied = $right <= $left || $this->currentRead($others)->toBase()
            ->where(static fn (BaseBuilder $place): BaseBuilder => $place
                ->whereBetween('_lft', $range)
                ->orWhereBetween('_rgt', $range))
            ->limit(1)
            ->value('id') !== null;

        if (! $occupied) {
            $this->newNestedSetQuery()->makeGap($right + 1, -($right - $left + 1));
        }
    }

    /**
     * Inside a transaction MySQL and MariaDB answer from the moment it first read anything, which may be
     * before the change this one waited for. A locking read answers from the latest committed state.
     *
     * @template TModel of Model
     *
     * @param  QueryBuilder<TModel>  $query
     * @return QueryBuilder<TModel>
     */
    private function currentRead(QueryBuilder $query): QueryBuilder
    {
        return PageTreeLock::isHeld($this->getConnection()) ? $query->lockForUpdate() : $query;
    }
}
