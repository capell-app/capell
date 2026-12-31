<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Upgrade;

use Capell\Admin\Actions\RepairCopiedPageTextAction;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Support\Upgrade\AbstractUpgradeStep;
use Override;

/** Repairs, once, the text of copied pages; see {@see RepairCopiedPageTextAction}. */
final class RepairCopiedPageTextStep extends AbstractUpgradeStep
{
    public function id(): string
    {
        return RepairCopiedPageTextAction::LOG_KEY;
    }

    public function label(): string
    {
        return (string) __('capell-admin::message.upgrade_copied_page_text_label');
    }

    #[Override]
    public function package(): string
    {
        return 'capell-app/admin';
    }

    public function run(UpgradeContext $context): bool
    {
        $result = RepairCopiedPageTextAction::run();

        $repaired = $result['repaired'];
        $left = count($result['lost']) + count($result['failed']);

        if ($repaired > 0) {
            $context->addNote(trans_choice('capell-admin::message.upgrade_copied_page_text_repaired', $repaired, ['count' => $repaired]));
        }

        if ($left > 0) {
            $context->addNote(trans_choice('capell-admin::message.upgrade_copied_page_text_left', $left, ['count' => $left]));
        }

        return true;
    }
}
