<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Actions\BuildPageRestoreNoticeAction;
use Capell\Admin\Actions\RestorePageCascadeAction;
use Capell\Admin\Support\Bin\Bin;
use Capell\Admin\Support\Bin\RestoredAddressWords;
use Capell\Admin\Support\Media\RestoredPhotosMessage;
use Capell\Admin\Support\Pages\DeletedPageTypes;
use Capell\Core\Actions\CollectPageRestoreCascadeIdsAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\PageRestoreSlugConflictException;
use Capell\Core\Models\Page;
use Capell\Core\Support\Url\FreeAddressesForRestore;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Brings back a page with the pages that were deleted with it. A package's own page-like record, such as an
 * article, has no such pages and comes back by its own restore.
 */
final class RestorePageAction extends RestoreAction
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Bin::bringsBack($this);
        $this->successNotification(RestoredPhotosMessage::addTo(...));
        $this->failureNotificationBody('<p>' . e(__('capell::message.restore_cancelled')) . '</p>');

        $this->modalDescription(static fn (Model $record): string => self::question($record));
        $this->using(fn (Model $record): bool => $record instanceof Page ? $this->restorePage($record) : RestoreRecordAction::restore($record));
    }

    private static function question(Model $record): string
    {
        $question = (string) __('filament-actions::modal.confirmation');

        if (! $record instanceof Page || ! $record->trashed()) {
            return $question;
        }

        $ids = CollectPageRestoreCascadeIdsAction::run($record);
        // Pages below this one that were deleted separately, or before Capell recorded what went together, stay deleted.
        $leavesPagesBehind = BuildPageRestoreNoticeAction::run($record, $ids) !== null;

        return implode(' ', array_filter([
            $leavesPagesBehind ? (string) __('capell-admin::message.page_restore_historical_notice') : null,
            DeletedPageTypes::of($record, $ids)->beforeRestore(),
            RestoredAddressWords::before(FreeAddressesForRestore::plan($record, $ids)),
            self::isSeenAtOnce($record) ? (string) __('capell-admin::bin.seen_at_once') : null,
        ])) ?: $question;
    }

    private static function isSeenAtOnce(Page $record): bool
    {
        return PublishVisibilityStateEnum::fromDates($record->visible_from, $record->visible_until, trashed: false) === PublishVisibilityStateEnum::published;
    }

    private function restorePage(Page $record): bool
    {
        try {
            $result = RestorePageCascadeAction::make()->restoreWithResult($record, atFreeAddress: true);
        } catch (PageRestoreSlugConflictException $pageRestoreSlugConflictException) {
            $this->failureNotification(Notification::make()
                ->title(__('capell-admin::message.page_restore_address_taken'))
                ->body(__('capell-admin::message.page_restore_address_taken_info', ['addresses' => implode(', ', array_keys($pageRestoreSlugConflictException->collisions))]))
                ->warning());

            return false;
        }

        if ($result->refusal !== null) {
            $this->failureNotification(Notification::make()
                ->title(__('capell-admin::message.page_restore_type_deleted'))
                ->body(e($result->refusal))
                ->warning());
        }

        if ($result->restored && $result->notice !== null) {
            $this->successNotification(RestoredPhotosMessage::addTo(Notification::make()
                ->title($result->newAddress === null
                    ? trans_choice('capell-admin::bin.undone', 1)
                    : (string) __('capell-admin::bin.back_at', ['address' => $result->newAddress]))
                ->body($result->notice)->warning()));
        }

        return $result->restored;
    }
}
