<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Concerns;

use Filament\Actions\ReplicateAction;

/**
 * Filament calls this "Replicate". Capell says "Copy".
 *
 * @mixin ReplicateAction
 */
trait NamesItselfCopy
{
    protected function nameItselfCopy(): void
    {
        $this->label(fn (): string => (string) __('capell-admin::button.copy'))
            ->modalHeading(fn (self $action): string => (string) __('capell-admin::heading.copy_record', ['name' => $action->getRecordTitle()]))
            ->modalSubmitActionLabel(fn (): string => (string) __('capell-admin::button.copy'))
            ->successNotificationTitle(fn (self $action): string => (string) __('capell-admin::message.replicate_success', ['name' => $action->getRecordTitle()]));
    }
}
