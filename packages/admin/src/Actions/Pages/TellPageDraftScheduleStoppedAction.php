<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Actions\Publishing\FindPagePublishersAction;
use Capell\Admin\Support\Notifications\NotificationBell;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Contracts\Pageable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Tells whoever chose the date that a draft does not go live by itself any more, or, when they are gone, the people
 * who may publish the page.
 *
 * @method static void run(Model $record, ?Model $scheduler, string $reason)
 */
final class TellPageDraftScheduleStoppedAction
{
    use AsFake;
    use AsObject;

    public function handle(Model $record, ?Model $scheduler, string $reason): void
    {
        // Nobody's save or publish fails because a message could not be sent.
        try {
            DB::transaction(function () use ($record, $scheduler, $reason): void {
                $people = ($scheduler instanceof User ? collect([$scheduler]) : FindPagePublishersAction::run($record))
                    ->filter(static fn (User $person): bool => method_exists($person, 'notify') && NotificationBell::worksFor($person));

                if ($people->isEmpty()) {
                    return;
                }

                Notification::make()
                    ->warning()
                    ->title(__('capell-admin::page_saving.schedule_stopped_title', ['page' => (string) $record->getAttribute('name')]))
                    ->body($reason)
                    ->actions($record instanceof Pageable ? [
                        Action::make('openPage')
                            ->label(__('capell-admin::page_saving.open_page'))
                            ->url(GetEditPageResourceUrlAction::run($record))
                            ->markAsRead(),
                    ] : [])
                    ->sendToDatabase($people);
            });
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
