<?php

declare(strict_types=1);

namespace Capell\Core\Data\PageTree;

/** What is wrong with the page tree, if anything. Pages in the trash are counted too: they can come back. */
final readonly class PageTreeHealthData
{
    public const string REPAIR_COMMAND = 'php artisan capell:repair-page-tree';

    /**
     * @param  int  $pages  every page that was checked
     * @param  int  $misplaced  pages the tree puts somewhere other than under their own parent
     * @param  list<int>  $brokenParentIds  pages whose parent is missing, on another site, or leads back to the page
     */
    public function __construct(
        public int $pages,
        public int $misplaced,
        public array $brokenParentIds,
    ) {}

    public function isSound(): bool
    {
        return $this->misplaced === 0;
    }

    /** Whether every page names a parent it can really have, so the tree can be rebuilt without a decision. */
    public function hasSoundParents(): bool
    {
        return $this->brokenParentIds === [];
    }

    /** What was found, in words for the person who runs the site. */
    public function summary(): string
    {
        $found = [];

        if (! $this->isSound()) {
            $found[] = trans_choice('capell-core::health.page_tree.misplaced', $this->misplaced);
        }

        if (! $this->hasSoundParents()) {
            $found[] = trans_choice('capell-core::health.page_tree.without_parent', count($this->brokenParentIds), ['pages' => $this->brokenParentList()]);
        }

        return $found === [] ? (string) __('capell-core::health.page_tree.passed') : implode(' ', $found);
    }

    /** What to do about it, or null when there is nothing to do. */
    public function remedy(): ?string
    {
        $steps = [];

        if (! $this->isSound()) {
            $steps[] = (string) __('capell-core::health.page_tree.repair', ['command' => self::REPAIR_COMMAND]);
        }

        if (! $this->hasSoundParents()) {
            $steps[] = (string) __('capell-core::health.page_tree.choose_parent');
        }

        return $steps === [] ? null : implode(' ', $steps);
    }

    private function brokenParentList(): string
    {
        $shown = implode(', ', array_map(static fn (int $id): string => '#' . $id, array_slice($this->brokenParentIds, 0, 10)));

        return count($this->brokenParentIds) > 10 ? $shown . '…' : $shown;
    }
}
