<?php

declare(strict_types=1);

namespace Capell\Core\Support\PageTree;

use Capell\Core\Models\Page;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * The pages above and beneath a page, found through each page's own parent and never leaving its site.
 *
 * Anything that writes to or deletes a page's relatives must use this. The tree numbers (`_lft`, `_rgt`) are
 * only an order derived from the parents: when they are wrong they can place a page beneath a page of
 * another site.
 */
final class PageFamily
{
    /**
     * Every page beneath this one, in the trash or not, with parents before their children.
     *
     * @param  bool  $lock  lock the rows and read their latest committed state; needs an open transaction
     * @param  list<int>  $known  pages already found, with everything beneath them; left out and not followed
     * @return list<int>
     */
    public static function descendantIds(Page $page, bool $lock = false, array $known = []): array
    {
        $found = [];
        $parents = [(int) $page->getKey()];

        while ($parents !== []) {
            $children = [];

            foreach (array_chunk($parents, 500) as $chunk) {
                $children = [...$children, ...self::rows($page, $lock)
                    ->whereIn('parent_id', $chunk)
                    ->where('site_id', $page->site_id)
                    ->pluck('id')
                    ->map(intval(...))
                    ->all()];
            }

            // A page that leads back to itself is followed once.
            $parents = array_values(array_diff($children, $found, $known, [(int) $page->getKey()]));
            $found = [...$found, ...$parents];
        }

        return $found;
    }

    /**
     * Every page above this one, in the trash or not, nearest first.
     *
     * @param  bool  $lock  lock the rows and read their latest committed state; needs an open transaction
     * @return list<int>
     */
    public static function ancestorIds(Page $page, bool $lock = false): array
    {
        $found = [];
        $parentId = $page->parent_id;

        while ($parentId !== null && (int) $parentId !== (int) $page->getKey() && ! in_array((int) $parentId, $found, true)) {
            $parent = self::rows($page, $lock)->where('id', $parentId)->where('site_id', $page->site_id)->first(['id', 'parent_id']);

            if ($parent === null) {
                break;
            }

            $found[] = (int) $parent->id;
            $parentId = $parent->parent_id;
        }

        return $found;
    }

    /**
     * Put the pages above a page in address order, from the top of the site down.
     *
     * @template TPage of Page
     *
     * @param  Collection<int, TPage>  $ancestors
     * @return Collection<int, TPage>
     */
    public static function fromTheTop(Collection $ancestors, int $nearestId): Collection
    {
        $byId = $ancestors->keyBy(static fn (Page $ancestor): int => (int) $ancestor->getKey());
        $ordered = [];
        $id = $nearestId;

        while (($ancestor = $byId->get($id)) !== null) {
            array_unshift($ordered, $ancestor);
            $byId->forget($id);
            $id = (int) $ancestor->parent_id;
        }

        if ($byId->isEmpty()) {
            return new Collection($ordered);
        }

        // One in between was left out by the caller's own conditions, so look the whole way up.
        $nearest = $ancestors->firstOrFail()->newQueryWithoutScopes()->find($nearestId, ['id', 'parent_id', 'site_id']);
        $fromNearest = $nearest instanceof Page ? array_flip([$nearestId, ...self::ancestorIds($nearest)]) : [];

        return $ancestors
            ->sortByDesc(static fn (Page $ancestor): int => $fromNearest[(int) $ancestor->getKey()] ?? PHP_INT_MAX)
            ->values();
    }

    private static function rows(Page $page, bool $lock): Builder
    {
        return $page->getConnection()->table($page->getTable())->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate());
    }
}
