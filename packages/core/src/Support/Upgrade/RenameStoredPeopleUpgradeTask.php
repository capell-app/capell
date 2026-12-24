<?php

declare(strict_types=1);

namespace Capell\Core\Support\Upgrade;

use Capell\Core\Actions\Upgrade\RenameStoredPeopleAction;
use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Override;

/**
 * Runs on every upgrade, not once: an extension that was switched off or not there yet is reached by the next one.
 */
final class RenameStoredPeopleUpgradeTask implements UpgradeTaskContract
{
    #[Override]
    public function label(): string
    {
        return (string) __('capell-core::message.stored_people_label');
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        foreach (RenameStoredPeopleAction::run()->lines(dryRun: false) as $line) {
            $context->addNote($line);
        }

        return true;
    }
}
