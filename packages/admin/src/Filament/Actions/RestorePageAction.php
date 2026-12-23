<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Actions\BuildPageRestoreNoticeAction;
use Capell\Admin\Actions\RestorePageCascadeAction;
use Capell\Admin\Support\Media\RestoredPhotosMessage;
use Capell\Core\Actions\CollectPageRestoreCascadeIdsAction;
use Capell\Core\Exceptions\PageRestoreSlugConflictException;
use Capell\Core\Models\Page;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Override;

final class RestorePageAction extends RestoreAction
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->successNotification(RestoredPhotosMessage::addTo(...));

        $this->modalDescription(static fn (Page $record): string => self::leavesPagesBehind($record)
            ? (string) __('capell-admin::message.page_restore_historical_notice')
            : (string) __('filament-actions::modal.confirmation'));

        $this->using(function (Page $record): bool {
            try {
                $result = RestorePageCascadeAction::make()->restoreWithResult($record);
            } catch (PageRestoreSlugConflictException $pageRestoreSlugConflictException) {
                $this->failureNotification(Notification::make()
                    ->title(__('capell-admin::message.page_restore_address_taken'))
                    ->body(__('capell-admin::message.page_restore_address_taken_info', ['addresses' => implode(', ', array_keys($pageRestoreSlugConflictException->collisions))]))
                    ->warning());

                return false;
            }

            if ($result->restored && $result->notice !== null) {
                $this->successNotification(RestoredPhotosMessage::addTo(Notification::make()
                    ->title(__('capell-admin::message.record_restored'))
                    ->body($result->notice)->warning()));
            }

            return $result->restored;
        });
        $this->failureNotificationTitle(__('capell-admin::message.restore_cascade_denied'));
    }

    /** Pages below this one that were deleted separately, or before Capell recorded what went together, stay deleted. */
    private static function leavesPagesBehind(Page $record): bool
    {
        return $record->trashed() && BuildPageRestoreNoticeAction::run($record, CollectPageRestoreCascadeIdsAction::run($record)) !== null;
    }
}
