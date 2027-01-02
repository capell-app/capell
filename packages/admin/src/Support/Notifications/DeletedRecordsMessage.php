<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Notifications;

use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Support\Bin\Bin;
use Capell\Admin\Support\Bin\UndoTicket;
use Capell\Core\Support\Content\RecordTypeName;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Says in the message after a delete where the record can be brought back, with a link that opens the
 * list with only deleted records. People who may not bring it back are not sent there.
 */
final class DeletedRecordsMessage
{
    /** @param  class-string<resource>  $resource  a list with Filament's trashed filter */
    public static function url(string $resource): string
    {
        return ListKit::listUrl($resource, ['trashed' => ['value' => '0']]);
    }

    public static function afterOne(Notification $notification, Component $livewire, Model $record): Notification
    {
        return self::addTo($notification, $livewire, [$record]);
    }

    /** @param  iterable<Model>  $records */
    public static function afterSeveral(Notification $notification, Component $livewire, iterable $records): Notification
    {
        return self::addTo($notification, $livewire, $records);
    }

    /** @param  iterable<Model>  $records */
    private static function addTo(Notification $notification, Component $livewire, iterable $records): Notification
    {
        if (! $livewire instanceof ResourcePage) {
            return $notification;
        }

        $resource = $livewire::getResource();

        if (! is_subclass_of($resource, Resource::class)) {
            return $notification;
        }

        if (! self::listsDeleted($livewire, $resource)) {
            return $notification;
        }

        $deleted = self::readDeleted($records);
        $body = (string) $notification->getBody();
        $kept = $deleted !== [] && collect($deleted)->every(Bin::isKept(...)) ? Bin::keptFor() : null;

        if ($kept !== null) {
            $notification->body($body === '' ? $kept : $body . "\n" . $kept);
        }

        $restorable = array_values(array_filter($deleted, static fn (Model $record): bool => Gate::allows('restore', $record)));

        if ($restorable === [] || ! $resource::canViewAny()) {
            return $notification;
        }

        if ($kept !== null) {
            $undo = UndoTicket::addressFor($restorable);

            return $notification->actions([
                ...($undo === null ? [] : [Action::make('undo')
                    ->label(__('capell-admin::bin.undo'))
                    ->button()
                    ->url($undo)
                    ->postToUrl()]),
                Action::make('show-deleted')
                    ->label(__('capell-admin::bin.open'))
                    ->link()
                    ->url(self::url($resource)),
            ]);
        }

        $label = RecordTypeName::inSentence($resource::getPluralModelLabel());
        // Beneath the name of a record that was kept, "it" would mean that one.
        $line = $body === ''
            ? trans_choice('capell-admin::message.deleted_bring_back', count($deleted))
            : trans_choice('capell-admin::message.deleted_ones_bring_back', count($deleted));

        return $notification
            ->body($body === '' ? $line : $body . "\n" . $line)
            ->actions([
                Action::make('show-deleted')
                    ->label(__('capell-admin::button.show_deleted', ['label' => $label]))
                    ->button()
                    ->url(self::url($resource)),
            ]);
    }

    /**
     * A package's list may have no deleted filter; the link would open the ordinary list and break the promise.
     *
     * @param  class-string<resource>  $resource
     */
    private static function listsDeleted(ResourcePage $livewire, string $resource): bool
    {
        if ($livewire instanceof ListRecords) {
            return $livewire->getTable()->getFilter('trashed') instanceof BaseFilter;
        }

        $list = ($resource::getPages()['index'] ?? null)?->getPage();
        $list = $list === null ? null : resolve($list);

        if (! $list instanceof ListRecords) {
            return false;
        }

        $table = Table::make($list);
        $resource::configureTable($table);

        return $list->table($table)->getFilter('trashed', withHidden: true) instanceof BaseFilter;
    }

    /**
     * Read again: a delete may work on its own copy of the record, and some of a selection may be left.
     *
     * @param  iterable<Model>  $records
     * @return list<Model>
     */
    private static function readDeleted(iterable $records): array
    {
        $deleted = [];

        foreach ($records as $record) {
            $fresh = $record->fresh();

            if ($fresh instanceof Model && method_exists($fresh, 'trashed') && $fresh->trashed()) {
                $deleted[] = $fresh;
            }
        }

        return $deleted;
    }
}
