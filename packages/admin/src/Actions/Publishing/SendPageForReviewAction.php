<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Publishing;

use Capell\Admin\Data\Publishing\PageSentForReviewData;
use Capell\Admin\Support\Publishing\PagesWaitingForReview;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\Publishing\Review\SubmitPageForReviewAction;
use Capell\Core\Models\Page;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Hands a page to the people who may publish it: it waits on their dashboard, and each is told once in the
 * admin's notifications. Sending a page that is waiting already changes nothing.
 *
 * @method static PageSentForReviewData run(Page $page, User $sender)
 */
final class SendPageForReviewAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $page, User $sender): PageSentForReviewData
    {
        if (PagesWaitingForReview::includes($page)) {
            return new PageSentForReviewData(wasAlreadyWaiting: true, peopleTold: 0);
        }

        SubmitPageForReviewAction::run($page);

        return new PageSentForReviewData(wasAlreadyWaiting: false, peopleTold: $this->tellPublishers($page, $sender));
    }

    private function tellPublishers(Page $page, User $sender): int
    {
        if (! Schema::hasTable('notifications')) {
            return 0;
        }

        $people = FindPagePublishersAction::run($page)->reject(fn (User $person): bool => $person->is($sender));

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
