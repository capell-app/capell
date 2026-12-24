<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media\Actions;

use Capell\Admin\Actions\Media\ApplyMediaBatchMetadataAction;
use Capell\Admin\Actions\Media\DescribeMediaReviewAction;
use Capell\Core\Models\Media;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** Gives the selected media one alt text and rights credit, the two fields the health tiles ask people to fill in. */
final class SetMediaDetailsBulkAction
{
    public static function make(): BulkAction
    {
        return BulkAction::make('set-media-details')
            ->label(__('capell-admin::bulk_actions.media_set_details'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalHeading(__('capell-admin::bulk_actions.media_set_details_heading'))
            ->modalDescription(fn (Collection $records): string => __('capell-admin::bulk_actions.media_set_details_description') . ' ' . __('capell-admin::bulk_actions.media_selected_count', [
                'count' => $records->count(),
            ]))
            ->schema([
                TextInput::make('alt')
                    ->label(__('capell-admin::bulk_actions.media_set_details_alt'))
                    ->maxLength(255),
                TextInput::make('credit')
                    ->label(__('capell-admin::bulk_actions.media_set_details_credit'))
                    ->maxLength(255),
            ])
            ->action(function (Collection $records, array $data): void {
                $ids = $records
                    ->filter(fn (mixed $record): bool => $record instanceof Media)
                    ->map(fn (Media $record): int => (int) $record->getKey())
                    ->values()
                    ->all();

                $alt = is_string($data['alt'] ?? null) ? $data['alt'] : null;
                $credit = is_string($data['credit'] ?? null) ? $data['credit'] : null;

                $updated = ApplyMediaBatchMetadataAction::run($ids, null, $alt, $credit);
                $notice = $updated < count($ids) ? self::reviewNotice($records) : null;

                Notification::make()
                    ->title(trans_choice('capell-admin::bulk_actions.media_set_details_done', $updated, ['count' => $updated]))
                    ->body($notice === null ? null : __('capell-admin::bulk_actions.media_set_details_kept') . ' ' . $notice)
                    ->when($updated > 0, fn (Notification $notification): Notification => $notification->success(), fn (Notification $notification): Notification => $notification->warning())
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Why a file was left as it is, and whom to ask, when visitors see it.
     *
     * @param  Collection<array-key, Model>  $records
     */
    private static function reviewNotice(Collection $records): ?string
    {
        foreach ($records as $record) {
            $notice = $record instanceof Media ? DescribeMediaReviewAction::run($record, auth()->user()) : null;

            if ($notice !== null) {
                return $notice;
            }
        }

        return null;
    }
}
