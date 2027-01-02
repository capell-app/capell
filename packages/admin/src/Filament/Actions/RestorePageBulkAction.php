<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Actions\RestorePageCascadeAction;
use Capell\Admin\Support\Bin\Bin;
use Capell\Admin\Support\Media\RestoredPhotosMessage;
use Capell\Admin\Support\Notifications\SelectionOutcome;
use Capell\Core\Exceptions\PageRestoreCancelledException;
use Capell\Core\Exceptions\RefusedWithReasonException;
use Capell\Core\Models\Page;
use Filament\Actions\RestoreBulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Override;

final class RestorePageBulkAction extends RestoreBulkAction
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Bin::bringsBack($this);
        $this->successNotification(RestoredPhotosMessage::addTo(...))
            ->failureNotification(RestoredPhotosMessage::addTo(...));

        $this->using(static function (self $action, EloquentCollection|Collection|LazyCollection $records): void {
            $notices = [];

            SelectionOutcome::of($action)->each($records, static function (Model $record) use (&$notices): bool {
                if (! $record instanceof Page) {
                    return false;
                }

                if ($record->fresh()?->trashed() === false) {
                    return true;
                }

                $result = RestorePageCascadeAction::make()->restoreWithResult($record);
                throw_if($result->refusal !== null, RefusedWithReasonException::class, (string) $result->refusal);
                throw_unless($result->restored, PageRestoreCancelledException::membersNotRestorable());

                if ($result->notice !== null) {
                    $notices[] = $result->notice;
                }

                return true;
            });

            if ($notices !== []) {
                Notification::make()->title(__('capell-admin::message.record_restored'))
                    ->body(implode("\n", array_unique($notices)))->warning()->send();
            }
        });
    }

    #[Override]
    public function shouldFetchSelectedRecords(): bool
    {
        return true;
    }
}
