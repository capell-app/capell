<?php

declare(strict_types=1);

namespace Capell\Admin\Http\Controllers;

use Capell\Admin\Actions\RestorePageCascadeAction;
use Capell\Admin\Filament\Actions\RestoreRecordAction;
use Capell\Admin\Support\Bin\UndoTicket;
use Capell\Admin\Support\Notifications\FailureReason;
use Capell\Core\Models\Page;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;
use Throwable;

/** The Undo button under the message after a delete. Each record asks again whether this person may bring it back. */
final class UndoDeleteController
{
    public function __invoke(string $ticket): RedirectResponse
    {
        $records = UndoTicket::recordsOf($ticket);
        $back = 0;
        $reasons = [];

        foreach ($records as $record) {
            try {
                [$restored, $reason] = $this->restore($record);
                $back += $restored ? 1 : 0;
                $reasons[] = $reason;
            } catch (Throwable $throwable) {
                $reasons[] = FailureReason::of($throwable)->toHtml();
            }
        }

        $reasons = array_values(array_unique(array_filter($reasons)));
        $title = match (true) {
            $back === 0 => __('capell-admin::bin.undo_failed'),
            $back < count($records) => __('capell-admin::bin.undone_some', ['count' => $back, 'total' => count($records)]),
            default => trans_choice('capell-admin::bin.undone', $back, ['count' => $back]),
        };
        $message = Notification::make()->title($title)
            ->body($reasons === [] && $back === 0 ? (string) __('capell-admin::bin.nothing_to_undo') : (implode(' ', $reasons) ?: null));

        ($back === count($records) && $back > 0 ? $message->success() : $message->warning())->send();

        return back(fallback: Filament::getCurrentOrDefaultPanel()?->getUrl() ?? '/');
    }

    public static function registerRoute(): void
    {
        Route::post('/undo-delete/{ticket}', self::class)->name('undo-delete');
    }

    /** @return array{bool, string|null} */
    private function restore(Model $record): array
    {
        if (! $record instanceof Page) {
            return [RestoreRecordAction::restore($record), null];
        }

        // Pages deleted with another one of the selection came back with it.
        if ($record->fresh()?->trashed() === false) {
            return [true, null];
        }

        $result = RestorePageCascadeAction::make()->restoreWithResult($record);

        return [$result->restored, $result->refusal === null ? $result->notice : e($result->refusal)];
    }
}
