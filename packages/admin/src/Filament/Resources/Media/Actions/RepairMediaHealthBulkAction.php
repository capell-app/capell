<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media\Actions;

use Capell\Admin\Actions\Media\RepairMediaHealthAction;
use Capell\Admin\Enums\MediaHealthRepairEnum;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\Media\MediaDisplay;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Admin\Support\Notifications\DeletedRecordsMessage;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Models\Media;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\User;
use InvalidArgumentException;
use Livewire\Component;

final class RepairMediaHealthBulkAction
{
    public static function markDecorative(): BulkAction
    {
        return self::make(
            name: 'mark-media-decorative',
            repair: MediaHealthRepairEnum::MarkDecorative,
            label: __('capell-admin::bulk_actions.media_mark_decorative'),
            heading: __('capell-admin::bulk_actions.media_mark_decorative_heading'),
            description: __('capell-admin::bulk_actions.media_mark_decorative_description'),
            icon: Heroicon::OutlinedEyeSlash,
            color: 'warning',
        );
    }

    public static function deleteUnused(): BulkAction
    {
        return self::make(
            name: 'delete-unused-media',
            repair: MediaHealthRepairEnum::DeleteUnused,
            label: __('capell-admin::bulk_actions.media_delete_unused'),
            heading: __('capell-admin::bulk_actions.media_delete_unused_heading'),
            description: __('capell-admin::bulk_actions.media_delete_unused_description'),
            icon: Heroicon::OutlinedTrash,
            color: 'danger',
        )->visible(static fn (): bool => CapellAbility::allows(ResourceEnum::Media->permission('delete')));
    }

    private static function make(
        string $name,
        MediaHealthRepairEnum $repair,
        string $label,
        string $heading,
        string $description,
        Heroicon $icon,
        string $color,
    ): BulkAction {
        return BulkAction::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->requiresConfirmation()
            ->modalHeading($heading)
            ->modalDescription(fn (Collection $records): string => $description . ' ' . __('capell-admin::bulk_actions.media_selected_count', [
                'count' => $records->count(),
            ]) . ($repair === MediaHealthRepairEnum::DeleteUnused ? ' ' . __('capell-admin::media_usage.versions_not_checked') : ''))
            ->action(function (Collection $records, Component $livewire) use ($repair): void {
                /** @var User $actor */
                $actor = auth()->user();

                $result = RepairMediaHealthAction::run(
                    selectedMedia: $records->filter(fn (mixed $record): bool => $record instanceof Media),
                    actor: $actor,
                    repair: $repair,
                );

                $notification = Notification::make()
                    ->title($repair === MediaHealthRepairEnum::DeleteUnused
                        ? trans_choice('capell-admin::bulk_actions.media_moved_to_trash', $result->repaired)
                        : __('capell-admin::bulk_actions.media_repair_done', [
                            'repaired' => $result->repaired,
                            'skipped' => $result->skippedCount(),
                        ]));

                if ($result->skipped !== []) {
                    $unreadable = $result->unreadableTable === null ? '' : __('capell-admin::bulk_actions.media_repair_unreadable_table', ['table' => e($result->unreadableTable)]) . "\n";
                    $notification->body($unreadable . implode("\n", array_map(
                        fn (array $row): string => self::skippedLine($repair, $row['reason'], $records->find($row['id'])),
                        $result->skipped,
                    )));
                }

                if ($repair === MediaHealthRepairEnum::DeleteUnused) {
                    DeletedRecordsMessage::afterSeveral($notification, $livewire, $records);
                }

                $result->repaired > 0 ? $notification->success() : $notification->warning();
                $notification->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /** Which file stayed, by name, and why. The list this person chose it from shows the name as well. */
    private static function skippedLine(MediaHealthRepairEnum $repair, string $reason, mixed $record): string
    {
        $label = self::repairReasonLabel($reason);

        if (! $record instanceof Media) {
            return '• ' . e($label);
        }

        // A file in use stays for that reason, whoever may publish the page it is on.
        $use = $repair === MediaHealthRepairEnum::DeleteUnused && $reason !== 'inaccessible'
            ? resolve(MediaUseFinder::class)->for($record)
            : null;

        return '• ' . e(__('capell-admin::media_usage.kept_in_use', [
            'name' => MediaDisplay::name($record),
            'reason' => match (true) {
                $use === null => $label,
                ! $use->certain => __('capell-admin::media_usage.cannot_tell'),
                $use->total() > 0 => $use->summary(),
                default => $label,
            },
        ]));
    }

    private static function repairReasonLabel(string $reason): string
    {
        return match ($reason) {
            'inaccessible' => (string) __('capell-admin::bulk_actions.media_repair_reason_inaccessible'),
            'unauthorized' => (string) __('capell-admin::bulk_actions.media_repair_reason_unauthorized'),
            'needs_review' => (string) __('capell-admin::bulk_actions.media_repair_reason_needs_review'),
            'not_missing_alt' => (string) __('capell-admin::bulk_actions.media_repair_reason_not_missing_alt'),
            'not_an_image' => (string) __('capell-admin::bulk_actions.media_repair_reason_not_an_image'),
            'missing_language' => (string) __('capell-admin::bulk_actions.media_repair_reason_missing_language'),
            'missing_translation' => (string) __('capell-admin::bulk_actions.media_repair_reason_missing_translation'),
            'in_use' => (string) __('capell-admin::bulk_actions.media_repair_reason_in_use'),
            'delete_failed' => (string) __('capell-admin::bulk_actions.media_repair_reason_delete_failed'),
            default => throw new InvalidArgumentException('Unknown media health repair reason.'),
        };
    }
}
