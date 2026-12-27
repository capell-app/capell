<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Actions\Publishing\CancelScheduledRecordUnpublishAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordPublishAction;
use Capell\Admin\Actions\Publishing\ScheduleRecordUnpublishAction;
use Capell\Core\Actions\PageDrafts\LockPageDraftAction;
use Capell\Core\Data\Publishing\PublicationTransitionResultData;
use Capell\Core\Enums\Publishing\PublicationTransitionOutcome;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\PageDrafts\PageDraftParts;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Sets when a page goes live and when it comes down, together or not at all. Of a page that is live already, it is the
 * draft that goes live at that date.
 *
 * @method static void run(Model&Publishable $record, User $actor, ?CarbonImmutable $goesLive, ?CarbonImmutable $comesDown, ?string $openedRevision)
 */
final class SchedulePageAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly PageDraftParts $parts) {}

    /**
     * @param  string|null  $openedRevision  the draft this person saw, or null when the page had none
     *
     * @throws AuthorizationException when this person may not publish the page
     * @throws PageDraftSavedMeanwhileException when it is not the draft this person saw
     * @throws PageDraftNotPublishedException when the dates cannot be set, with the reason
     */
    public function handle(Model&Publishable $record, User $actor, ?CarbonImmutable $goesLive, ?CarbonImmutable $comesDown, ?string $openedRevision): void
    {
        $this->refuseUnless($goesLive instanceof CarbonImmutable || $comesDown instanceof CarbonImmutable, fn (): mixed => __('capell-admin::page_saving.choose_a_date'));
        $this->refuseUnless(! $goesLive instanceof CarbonImmutable || ! $comesDown instanceof CarbonImmutable || $comesDown->isAfter($goesLive), fn (): mixed => __('capell-admin::page_saving.comes_down_first'));

        DB::transaction(function () use ($record, $actor, $goesLive, $comesDown, $openedRevision): void {
            [$stored, $draft] = LockPageDraftAction::run($record, $actor, $openedRevision, writesPage: true);
            throw_unless(PageReviewGuard::mayPublish($actor, $stored), AuthorizationException::class, (string) __('capell-admin::message.publish_not_allowed'));

            if ($stored->publishVisibilityState() === PublishVisibilityStateEnum::published) {
                $this->scheduleDraft($stored, $draft, $actor, $goesLive);
            } else {
                $this->refuseUnless($goesLive instanceof CarbonImmutable, fn (): mixed => __('capell-admin::page_saving.choose_a_date'));

                // An end that was chosen before must not stand in the way of the new date.
                CancelScheduledRecordUnpublishAction::run($stored, $actor);
                $this->refuseUnless($this->isSet(ScheduleRecordPublishAction::run($stored, $actor, $goesLive)), fn (): mixed => __('capell-admin::message.publication_change_refused'));
            }

            $comesDown instanceof CarbonImmutable
                ? $this->refuseUnless($this->isSet(ScheduleRecordUnpublishAction::run($stored, $actor, $comesDown)), fn (): mixed => __('capell-admin::message.publication_change_refused'))
                : CancelScheduledRecordUnpublishAction::run($stored, $actor);
        });
    }

    private function scheduleDraft(Model $stored, ?PageDraft $draft, User $actor, ?CarbonImmutable $goesLive): void
    {
        if (! $goesLive instanceof CarbonImmutable) {
            $draft?->fill(['goes_live_at' => null, 'scheduled_by' => null])->save();

            return;
        }

        throw_unless($draft instanceof PageDraft && $goesLive->isFuture(), PageDraftNotPublishedException::class, (string) __('capell-admin::message.publication_change_refused'));

        // Nobody is there to ask when the date comes, so what the draft would replace is asked about now.
        $changes = [];

        foreach (array_intersect_key($this->parts->all(), $draft->parts ?? []) as $key => $part) {
            $changes = [...$changes, ...array_values($part->changedSince($stored, $draft->part($key) ?? []))];
        }

        $this->refuseUnless($changes === [], fn (): mixed => __('capell-admin::page_saving.live_changed_before_schedule', ['changes' => implode(', ', array_unique($changes))]));

        $draft->fill(['goes_live_at' => $goesLive, 'scheduled_by' => $actor->getAuthIdentifier()])->save();
    }

    private function isSet(PublicationTransitionResultData $result): bool
    {
        return in_array($result->outcome, [PublicationTransitionOutcome::Changed, PublicationTransitionOutcome::AlreadyCorrect], true);
    }

    private function refuseUnless(bool $isFine, callable $reason): void
    {
        throw_unless($isFine, PageDraftNotPublishedException::class, (string) $reason());
    }
}
