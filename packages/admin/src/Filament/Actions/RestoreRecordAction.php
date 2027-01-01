<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Support\Bin\Bin;
use Capell\Admin\Support\Media\RestoredPhotosMessage;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\RestoreAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Override;

/** Brings back one record. */
final class RestoreRecordAction extends RestoreAction
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Bin::bringsBack($this);

        $this->successNotification(RestoredPhotosMessage::addTo(...))
            ->failureNotificationBody('<p>' . e(__('capell::message.restore_cancelled')) . '</p>')
            ->using(self::restore(...));
    }

    /** The record is read again and locked first, so access lost since the screen opened counts. */
    public static function restore(Model $record): bool
    {
        return $record->getConnection()->transaction(static function () use ($record): bool {
            $locked = SiteAccess::current()->query($record::class)->onlyTrashed()->whereKey($record->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Model || ! method_exists($locked, 'restore')) {
                return false;
            }

            Gate::authorize('restore', $locked);

            return (bool) $locked->restore();
        });
    }
}
