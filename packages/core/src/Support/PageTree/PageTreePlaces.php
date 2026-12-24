<?php

declare(strict_types=1);

namespace Capell\Core\Support\PageTree;

use Capell\Core\Data\PageTree\PageTreeHealthData;
use Capell\Core\Models\Page;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * Compares the place each page has in the tree with the place its parent gives it.
 *
 * All pages are read, in the trash or not and whatever a package hides, because they all share the numbers.
 *
 * @phpstan-type PagePlace array{id: int, parent: int, left: int, right: int, depth: int}
 */
final readonly class PageTreePlaces
{
    /**
     * @param  array<int, PagePlace>  $pages  by id, in the order people see them; parent is 0 at the top level
     * @param  list<int>  $brokenParentIds
     */
    private function __construct(
        private array $pages,
        private array $brokenParentIds,
    ) {}

    /** @param  bool  $lock  lock every page and read its latest committed state; needs an open transaction */
    public static function read(Connection $connection, bool $lock = false): self
    {
        $rows = $connection->table((new Page)->getTable())
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())
            ->orderBy('_lft')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'site_id', '_lft', '_rgt', 'depth']);

        $sites = $rows->pluck('site_id', 'id')->map(intval(...))->all();
        $pages = [];
        $broken = [];

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $parent = (int) $row->parent_id;

            if ($row->parent_id !== null && ($sites[$parent] ?? null) !== (int) $row->site_id) {
                $broken[] = $id;
                $parent = 0;
            }

            $pages[$id] = ['id' => $id, 'parent' => $parent, 'left' => (int) $row->_lft, 'right' => (int) $row->_rgt, 'depth' => (int) $row->depth];
        }

        foreach (self::loops($pages) as $id) {
            $broken[] = $id;
            $pages[$id] = [...$pages[$id], 'parent' => 0];
        }

        sort($broken);

        return new self($pages, $broken);
    }

    public function health(): PageTreeHealthData
    {
        $misplaced = 0;
        $around = [];
        $last = 0;

        foreach ($this->pages as $page) {
            while ($around !== [] && $around[count($around) - 1]['right'] < $page['left']) {
                $last = array_pop($around)['right'];
            }

            $container = $around === [] ? null : $around[count($around) - 1];

            $isRight = $page['left'] > $last
                && $page['right'] > $page['left']
                && ($page['right'] - $page['left']) % 2 === 1
                && ($container === null || $page['right'] < $container['right'])
                && $page['parent'] === ($container['id'] ?? 0)
                && $page['depth'] === count($around);

            if (! $isRight) {
                $misplaced++;
            }

            $last = $page['left'];
            $around[] = $page;
        }

        return new PageTreeHealthData(count($this->pages), $misplaced, $this->brokenParentIds);
    }

    /**
     * The places that differ from what each page's parent says, with brothers and sisters in the order
     * they are in now.
     *
     * @return array<int, array{int, int, int}> page id to its left number, right number and depth
     */
    public function corrections(): array
    {
        $children = [];

        foreach ($this->pages as $id => $page) {
            $children[$page['parent']][] = $id;
        }

        $corrections = [];
        $next = 1;
        /** @var list<array{int, int, int}> $open id, depth and left number of the pages being numbered */
        $open = [];
        $waiting = [array_reverse($children[0] ?? [])];

        while ($waiting !== []) {
            $level = count($waiting) - 1;
            $id = array_pop($waiting[$level]);

            if ($id !== null) {
                $open[] = [$id, $level, $next++];
                $waiting[] = array_reverse($children[$id] ?? []);

                continue;
            }

            array_pop($waiting);

            if ($open === []) {
                continue;
            }

            [$id, $depth, $left] = array_pop($open);
            $place = [$left, $next++, $depth];
            $page = $this->pages[$id];

            if ($place !== [$page['left'], $page['right'], $page['depth']]) {
                $corrections[$id] = $place;
            }
        }

        return $corrections;
    }

    /**
     * One page from each loop of parents: with that one at the top level, the others lead somewhere.
     *
     * @param  array<int, PagePlace>  $pages
     * @return list<int>
     */
    private static function loops(array $pages): array
    {
        $loops = [];
        $settled = [];

        foreach (array_keys($pages) as $start) {
            $walked = [];
            $id = $start;

            while ($id !== 0 && ! isset($settled[$id])) {
                if (isset($walked[$id])) {
                    $loops[] = $id;

                    break;
                }

                $walked[$id] = true;
                $id = $pages[$id]['parent'];
            }

            $settled += $walked;
        }

        return $loops;
    }
}
