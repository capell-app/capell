<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Publishing;

use Capell\Admin\Data\Publishing\PageSentForReviewData;
use Capell\Admin\Support\Notifications\NotificationBell;
use Capell\Admin\Support\Publishing\PagesWaitingForReview;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\Publishing\Review\SubmitPageForReviewAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Support\Publishing\ReviewableRecords;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Hands a page to the people who may publish it: it waits on their dashboard, and each is told once in the
 * admin's notifications, if they can be. Sending a page that is waiting already changes nothing.
 *
 * @method static PageSentForReviewData run(Model&Pageable<covariant Model> $page, User $sender)
 */
final class SendPageForReviewAction
{
    use AsFake;
    use AsObject;

    /** @param  Model&Pageable<covariant Model>  $page  a page, or another record from {@see ReviewableRecords} */
    public function handle(Model&Pageable $page, User $sender): PageSentForReviewData
    {
        if (PagesWaitingForReview::includes($page)) {
            return new PageSentForReviewData(wasAlreadyWaiting: true, peopleTold: 0);
        }

        SubmitPageForReviewAction::run($page);

        // The page is on their dashboard by now, so failing to tell people never makes sending it fail.
        // A savepoint of its own: PostgreSQL refuses every later query in an open transaction once one has failed.
        try {
            $peopleTold = DB::transaction(fn (): int => $this->tellPublishers($page, $sender));
        } catch (Throwable $throwable) {
            report($throwable);
            $peopleTold = 0;
        }

        return new PageSentForReviewData(wasAlreadyWaiting: false, peopleTold: $peopleTold);
    }

    /** @param  Model&Pageable<covariant Model>  $page */
    private function tellPublishers(Model&Pageable $page, User $sender): int
    {
        $people = FindPagePublishersAction::run($page)
            ->filter(fn (User $person): bool => ! $person->is($sender) && method_exists($person, 'notify') && NotificationBell::worksFor($person));

        if ($people->isEmpty()) {
            return 0;
        }

        $name = $sender->getAttribute('name');

        Notification::make()
            ->icon('heroicon-o-clipboard-document-check')
            ->title(__('capell-admin::message.page_waiting_for_review', ['page' => $page->name]))
            ->body(__('capell-admin::message.page_waiting_for_review_body', [
                'name' => is_string($name) && $name !== '' ? $name : __('capell-admin::message.page_review_unknown_sender'),
                'site' => $page->site->name,
            ]))
            ->actions([
                Action::make('openPage')
                    ->label(__('capell-admin::button.open_page'))
                    ->url(GetEditPageResourceUrlAction::run($page))
                    ->markAsRead(),
            ])
            ->sendToDatabase($people);

        return $people->count();
    }
}
