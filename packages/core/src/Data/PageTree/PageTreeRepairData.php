<?php

declare(strict_types=1);

namespace Capell\Core\Data\PageTree;

final readonly class PageTreeRepairData
{
    /**
     * @param  int  $moved  pages whose place in the tree was corrected
     * @param  list<int>  $brokenParentIds  pages now at the top level of the tree until someone gives them a parent
     */
    public function __construct(
        public int $moved,
        public array $brokenParentIds,
    ) {}
}
