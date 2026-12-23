<?php

declare(strict_types=1);

namespace Capell\Core\Models\Relations;

use Capell\Core\Models\Builders\PageQueryBuilder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Walks up from a page to the top of its site. The pages the relation loaded are used first; when the
 * caller's own conditions or columns left a page out, the parents of all of them are read once.
 */
trait FollowsPageParents
{
    /** @var list<int> */
    private array $walksFrom = [];

    /** @var array<int, array{int|null, int}>|null page id to its parent and site */
    private ?array $parents = null;

    /**
     * @param  array<int, Model>  $models
     * @return list<int|string|null>
     */
    private function keysOf(array $models): array
    {
        return array_values(array_map(static function (Model $model): int|string|null {
            $key = $model->getKey();

            return is_int($key) || is_string($key) ? $key : null;
        }, $models));
    }

    /**
     * @param  array<int, Model>  $models
     * @param  array<int, Model>  $results
     */
    private function startWalking(array $models, array $results): void
    {
        $this->parents = null;
        $this->walksFrom = array_values(array_unique(array_map(
            static fn (Model $page): int => (int) $page->getKey(),
            [...array_values($models), ...array_values($results)],
        )));
    }

    /**
     * @param  array<int, Model>  $loaded
     * @return list<int> nearest first
     */
    private function parentsAbove(Model $page, array $loaded): array
    {
        $self = (int) $page->getKey();
        [$parentId, $siteId] = $this->parentAndSite($page) ?? $this->parents()[$self] ?? [null, 0];
        $above = [];

        while ($parentId !== null && $parentId !== $self && ! in_array($parentId, $above, true)) {
            $parent = isset($loaded[$parentId]) ? $this->parentAndSite($loaded[$parentId]) : null;
            $parent ??= $this->parents()[$parentId] ?? null;

            if ($parent === null || $parent[1] !== $siteId) {
                break;
            }

            $above[] = $parentId;
            $parentId = $parent[0];
        }

        return $above;
    }

    /** @return array{int|null, int}|null null when the page was loaded without these columns */
    private function parentAndSite(Model $page): ?array
    {
        $attributes = $page->getAttributes();

        if (! array_key_exists('parent_id', $attributes) || ! isset($attributes['site_id'])) {
            return null;
        }

        return [$attributes['parent_id'] === null ? null : (int) $attributes['parent_id'], (int) $attributes['site_id']];
    }

    /** @return array<int, array{int|null, int}> */
    private function parents(): array
    {
        if ($this->parents !== null) {
            return $this->parents;
        }

        $query = $this->getParent()->newQueryWithoutScopes();
        throw_unless($query instanceof PageQueryBuilder, LogicException::class, 'Page parents need the page query builder.');

        $this->parents = [];

        foreach ($query->whereAbove($this->walksFrom, andSelf: true)->toBase()->get(['id', 'parent_id', 'site_id']) as $row) {
            $this->parents[(int) $row->id] = [$row->parent_id === null ? null : (int) $row->parent_id, (int) $row->site_id];
        }

        return $this->parents;
    }
}
