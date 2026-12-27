<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Actions\Publishing\RecordPublishHistoryAction;
use Capell\Core\Actions\PageDrafts\LockPageDraftAction;
use Capell\Core\Actions\Publishing\TransitionPublicationAction;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Enums\Publishing\PublicationTransitionOutcome;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageDraft;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Takes away the dates a page, or its draft, was to go live and come down at. What visitors see now stays.
 *
 * @method static void run(Model&Publishable $record, User $actor)
 */
final class CancelPageScheduleAction
{
    use AsFake;
    use AsObject;

    /** @throws PageDraftNotPublishedException when this person may not change the dates */
    public function handle(Model&Publishable $record, User $actor): void
    {
        // Read before the transaction starts, so that the lock is the first thing in it: see LockPageDraftAction.
        $opened = PageDraft::of($record)?->revision;

        DB::transaction(function () use ($record, $actor, $opened): void {
            [$stored, $draft] = LockPageDraftAction::run($record, $actor, $opened, writesPage: true);
            $draft?->fill(['goes_live_at' => null, 'scheduled_by' => null])->save();

            $result = TransitionPublicationAction::run(new PublicationTransitionRequestData(
                record: $stored,
                transition: PublicationTransition::CancelSchedule,
                actor: $actor,
                now: CarbonImmutable::now(),
            ));

            throw_unless(in_array($result->outcome, [PublicationTransitionOutcome::Changed, PublicationTransitionOutcome::AlreadyCorrect], true), PageDraftNotPublishedException::class, (string) __('capell-admin::message.publication_change_refused'));

            if ($result->changed()) {
                RecordPublishHistoryAction::run($stored, [
                    'visible_from' => $result->visibleFrom?->toDateTimeString(),
                    'visible_until' => $result->visibleUntil?->toDateTimeString(),
                    'cancelled_schedule_by' => $actor->getAuthIdentifier(),
                ]);
            }
        });
    }
}
