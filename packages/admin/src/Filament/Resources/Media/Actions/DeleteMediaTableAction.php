<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media\Actions;

use Capell\Admin\Actions\Media\DeleteMediaAction;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Core\Models\Media;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/** Delete one file, from the Media list or the file's own page. It stands there switched off while the file is in use. */
final class DeleteMediaTableAction
{
    public static function make(): Action
    {
        return Action::make('delete-media')
            ->label(__('capell-admin::media_usage.delete'))
            ->icon(Heroicon::OutlinedTrash)
            // Grey while switched off, so it does not look like something to press.
            ->color(fn (Media $record): string => resolve(MediaUseFinder::class)->for($record)->preventsDeletion() ? 'gray' : 'danger')
            ->authorize(fn (Media $record): bool => Gate::allows('delete', $record))
            ->visible(fn (Media $record): bool => ! $record->trashed())
            ->disabled(fn (Media $record): bool => resolve(MediaUseFinder::class)->for($record)->preventsDeletion())
            ->tooltip(fn (Media $record): ?string => resolve(MediaUseFinder::class)->for($record)->reason($record->isFileBacked()))
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::media_usage.delete_heading'))
            ->modalDescription(__('capell-admin::media_usage.delete_description'))
            ->action(function (Media $record, Action $action): void {
                $use = DeleteMediaAction::run($record);

                if ($use !== null) {
                    Notification::make('media-in-use')
                        ->warning()
                        ->title(__('capell-admin::media_usage.not_deleted'))
                        ->body(e((string) $use->reason($record->isFileBacked())))
                        ->persistent()
                        ->send();

                    $action->halt();
                }

                Notification::make('media-deleted')
                    ->success()
                    ->title(__('capell-admin::media_usage.deleted'))
                    ->body(__('capell-admin::media_usage.delete_description'))
                    ->send();
            });
    }
}
