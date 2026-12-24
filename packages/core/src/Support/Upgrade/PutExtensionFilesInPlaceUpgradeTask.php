<?php

declare(strict_types=1);

namespace Capell\Core\Support\Upgrade;

use Capell\Core\Actions\Extensions\PutExtensionFilesInPlaceAction;
use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Override;

/** A new version of an extension brings new files. A failure is a note: the upgrade itself is sound. */
final class PutExtensionFilesInPlaceUpgradeTask implements UpgradeTaskContract
{
    #[Override]
    public function label(): string
    {
        return (string) __('capell-core::extensions.files.upgrade_task');
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        if (! PutExtensionFilesInPlaceAction::run()) {
            $context->addNote((string) __('capell-core::extensions.files.failed', ['command' => PutExtensionFilesInPlaceAction::COMMAND]));
        }

        return true;
    }
}
