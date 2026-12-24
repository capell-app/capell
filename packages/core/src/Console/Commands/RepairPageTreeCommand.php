<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Actions\PageTree\RepairPageTreeAction;
use Capell\Core\Exceptions\PageTreeBusyException;
use Illuminate\Console\Command;

final class RepairPageTreeCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'capell:repair-page-tree
        {--check : Say what is wrong without changing anything}';

    protected $description = 'Put every page back under its own parent in the page tree, without changing any address, status or date.';

    public function handle(): int
    {
        if ($this->option('check')) {
            $health = CheckPageTreeAction::run();
            $this->line($health->summary());

            if ($health->remedy() === null) {
                return self::SUCCESS;
            }

            $this->line($health->remedy());

            return self::FAILURE;
        }

        try {
            $repair = RepairPageTreeAction::run();
        } catch (PageTreeBusyException) {
            $this->error((string) __('capell-core::health.page_tree.repair_busy'));

            return self::FAILURE;
        }

        $this->info(trans_choice('capell-core::health.page_tree.repaired', $repair->moved));

        if ($repair->brokenParentIds !== []) {
            // What is left is a choice only the owner can make.
            $left = CheckPageTreeAction::run();
            $this->warn(trim($left->summary() . ' ' . $left->remedy()));
        }

        return self::SUCCESS;
    }
}
