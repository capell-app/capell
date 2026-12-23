<?php

declare(strict_types=1);

namespace Capell\Core\Models\Builders;

use Aimeos\Nestedset\QueryBuilder;
use Capell\Core\Actions\PageTree\RepairPageTreeAction;
use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Exceptions\PageTreeOutOfStepException;
use Capell\Core\Support\PageTree\PageTreeLock;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Finds the pages above and beneath a page through each page's own parent, inside its own site. The tree
 * numbers the library would use give the same answer while they are right, and pages of other sites when
 * they are wrong.
 *
 * @template TModel of Model
 *
 * @extends QueryBuilder<TModel>
 */
final class PageQueryBuilder extends QueryBuilder
{
    #[Override]
    public function whereAncestorOf(Model|int|string $id, bool $andSelf = false, string $boolean = 'and'): static
    {
        return $this->whereAbove([$this->keyOf($id)], $andSelf, $boolean);
    }

    #[Override]
    public function whereDescendantOf(Model|int|string $id, string $boolean = 'and', bool $not = false, bool $andSelf = false): static
    {
        return $this->whereBeneath([$this->keyOf($id)], $andSelf, $boolean, $not);
    }

    /**
     * @param  list<int|string|null>  $keys
     */
    public function whereAbove(array $keys, bool $andSelf = false, string $boolean = 'and'): static
    {
        return $this->whereInFamily($keys, 'relative.id = %s.parent_id', $andSelf, $boolean);
    }

    /**
     * @param  list<int|string|null>  $keys
     */
    public function whereBeneath(array $keys, bool $andSelf = false, string $boolean = 'and', bool $not = false): static
    {
        return $this->whereInFamily($keys, 'relative.parent_id = %s.id', $andSelf, $boolean, $not);
    }

    /**
     * The library's own repair saves each page it moves, which records history, changes the date it was
     * last edited, and stops on the first page because it loads only part of it.
     *
     * @param  array<int, string>  $extraColumns
     *
     * @phpstan-param  Model|null  $root
     */
    #[Override]
    public function fixTree(?Model $root = null, array $extraColumns = []): int
    {
        return RepairPageTreeAction::run($this->getModel()->getConnection())->moved;
    }

    /**
     * @param  array<string, int>  $nodeData
     */
    #[Override]
    public function moveNode(int|string $key, int $position, ?int $targetDepth = null, array $nodeData = []): int
    {
        // A plain read inside a longer transaction can miss the change this one waited for.
        $data = $nodeData ?: (clone $this)->when(PageTreeLock::isHeld($this->getModel()->getConnection()), static fn (self $query): self => $query->lockForUpdate())->getNodeData($key, true);
        [$left, $right] = [(int) $data['_lft'], (int) $data['_rgt']];

        // A page moving into itself was refused before this, so a place inside the page's own is a wrong number.
        throw_if($left < 1 || $right <= $left || ($right - $left) % 2 === 0 || ($left < $position && $position <= $right), PageTreeOutOfStepException::class, 'The page is not where the page tree says it is.');

        return parent::moveNode($key, $position, $targetDepth, $data);
    }

    private function keyOf(Model|int|string $id): int|string|null
    {
        if (! $id instanceof Model) {
            return $id;
        }

        $key = $id->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }

    /**
     * @param  list<int|string|null>  $keys
     * @param  literal-string  $step
     */
    private function whereInFamily(array $keys, string $step, bool $andSelf, string $boolean, bool $not = false): static
    {
        $grammar = $this->query->getGrammar();
        $page = $this->getModel();
        $table = $grammar->wrapTable($page->getTable());
        $key = $grammar->wrap($page->qualifyColumn($page->getKeyName()));
        $keys = array_values(array_filter($keys, static fn (int|string|null $value): bool => $value !== null));

        if ($keys === []) {
            $this->query->whereRaw($not ? '1 = 1' : '1 = 0', [], $boolean);

            return $this;
        }

        $places = implode(', ', array_fill(0, count($keys), '?'));
        $relatives = static fn (string $of): string => sprintf('select relative.id, relative.parent_id, relative.site_id from %s relative inner join %s on ', $table, $of === 'family' ? 'family' : $table . ' ' . $of)
            . sprintf($step, $of) . sprintf(' and relative.site_id = %s.site_id', $of);

        // Starting one step away leaves the page itself out. UNION, not UNION ALL, ends a loop of parents.
        $start = $andSelf
            ? sprintf('select id, parent_id, site_id from %s where id in (%s)', $table, $places)
            : sprintf('%s where page.id in (%s)', $relatives('page'), $places);

        new SqlFragment(sprintf(
            '%s %s (with recursive family (id, parent_id, site_id) as (%s union %s) select id from family)',
            $key,
            $not ? 'not in' : 'in',
            $start,
            $relatives('family'),
        ), $keys)->applyWhere($this->query, $boolean);

        return $this;
    }
}
