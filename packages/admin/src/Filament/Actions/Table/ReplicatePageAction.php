<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Table;

use Capell\Admin\Filament\Actions\Concerns\CanReplicatePage;
use Capell\Admin\Filament\Actions\Concerns\NamesItselfCopy;
use Capell\Core\Models\Page;
use Filament\Actions\Action;
use Filament\Actions\ReplicateAction;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Override;

class ReplicatePageAction extends ReplicateAction
{
    use CanReplicatePage;
    use NamesItselfCopy;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->nameItselfCopy();

        $this->slideOver()
            ->groupedIcon('heroicon-o-square-2-stack')
            ->successNotificationTitle(fn (self $action): string => $action->replicatePageSuccessTitle())
            // The list stays where it is, so the message is the way to the copy.
            ->successNotification(fn (Notification $notification, self $action): Notification => ($replica = $action->getReplica()) instanceof Page
                ? $notification->actions([Action::make('openCopy')->label(__('capell-admin::button.open_copy'))->link()->url($action->replicaEditUrl($replica))])
                : $notification)
            ->modal()
            ->modalWidth(Width::ScreenLarge)
            ->closeModalByClickingAway(false)
            ->fillForm($this->replicatePageFillForm(...))
            ->afterFormFilled($this->replicatePageAfterFormFilled(...))
            ->schema($this->replicatePageSchema(...))
            ->action($this->replicatePageAction(...));
    }
}
