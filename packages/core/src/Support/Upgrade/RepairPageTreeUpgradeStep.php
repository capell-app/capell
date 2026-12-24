<?php

declare(strict_types=1);

namespace Capell\Core\Support\Upgrade;

use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Actions\PageTree\RepairPageTreeAction;
use Capell\Core\Data\UpgradeContext;
use Override;

/**
 * Puts right a page tree that was damaged when two people changed pages at the same moment.
 *
 * It repairs by itself only when every page names a parent on its own site. The places then follow from
 * the parents alone, and only the tree numbers are written. When a page has no usable parent, where it
 * belongs is the owner's choice, so the upgrade changes nothing and says which command to run.
 */
final class RepairPageTreeUpgradeStep extends AbstractUpgradeStep
{
    public function id(): string
    {
        return 'core.repair-page-tree';
    }

    public function label(): string
    {
        return 'Check that every page is under its own parent';
    }

    #[Override]
    public function shouldRun(UpgradeContext $context): bool
    {
        return ! CheckPageTreeAction::run()->isSound();
    }

    public function run(UpgradeContext $context): bool
    {
        $health = CheckPageTreeAction::run();

        if (! $health->hasSoundParents()) {
            $context->addNote(trim($health->summary() . ' ' . $health->remedy()));

            return true;
        }

        $context->addNote(trans_choice('capell-core::health.page_tree.repaired', RepairPageTreeAction::run()->moved));

        return true;
    }

    /** The old places were wrong, so there is nothing worth going back to. */
    #[Override]
    public function rollback(UpgradeContext $context): bool
    {
        return true;
    }
}
