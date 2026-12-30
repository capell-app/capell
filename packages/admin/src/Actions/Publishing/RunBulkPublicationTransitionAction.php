<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Publishing;

use Capell\Admin\Actions\Pages\PublishPageDraftAction;
use Capell\Admin\Data\Publishing\BulkPublicationPreviewData;
use Capell\Core\Actions\Publishing\EvaluatePublicationTransitionAction;
use Capell\Core\Actions\Publishing\TransitionPublicationAction;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Data\Publishing\PublicationTransitionResultData;
use Capell\Core\Enums\Publishing\PublicationTransition;
use Capell\Core\Enums\Publishing\PublicationTransitionOutcome;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageDraft;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class RunBulkPublicationTransitionAction
{
    use AsFake;
    use AsObject;

    /** @param Collection<int, Model&Publishable> $records */
    public function handle(
        Collection $records,
        Authenticatable $actor,
        PublicationTransition $transition,
        CarbonImmutable $now,
        ?CarbonImmutable $requestedTime = null,
    ): BulkPublicationPreviewData {
        $executed = [];
        $counts = array_fill_keys(array_column(PublicationTransitionOutcome::cases(), 'value'), 0);

        foreach ($records as $record) {
            $request = new PublicationTransitionRequestData(
                record: $record,
                transition: $transition,
                actor: $actor,
                now: $now,
                requestedTime: $requestedTime,
            );
            $draft = $this->draftToTakeAlong($request);
            $result = $draft instanceof PageDraft && $actor instanceof User
                ? $this->transitionWithDraft($request, $draft, $actor)
                : TransitionPublicationAction::run($request);
            $counts[$result->outcome->value]++;
            $key = $record->getKey();
            $executed[] = [
                'id' => is_int($key) || is_string($key) ? $key : (string) $key,
                'label' => $this->label($record),
                'result' => $result,
            ];
        }

        return new BulkPublicationPreviewData($executed, $counts);
    }

    /**
     * What somebody saved as a draft of a page nobody sees yet is kept beside the page, such as everything built in the
     * visual editor. It goes live with the page.
     */
    private function draftToTakeAlong(PublicationTransitionRequestData $request): ?PageDraft
    {
        if (! in_array($request->transition, [PublicationTransition::PublishNow, PublicationTransition::SchedulePublish], true)
            || $request->record->publishVisibilityState($request->now) === PublishVisibilityStateEnum::published) {
            return null;
        }

        return PageDraft::of($request->record);
    }

    /** The draft goes in the page and the page gets its date, as the page's own form does it, or neither happens. */
    private function transitionWithDraft(PublicationTransitionRequestData $request, PageDraft $draft, User $actor): PublicationTransitionResultData
    {
        $evaluator = resolve(EvaluatePublicationTransitionAction::class);

        DB::beginTransaction();

        try {
            PublishPageDraftAction::run($request->record, $actor, $draft->revision, makesVisible: false);
            $request->record->refresh();
            $result = TransitionPublicationAction::run($request);
            $result->changed() ? DB::commit() : DB::rollBack();
        } catch (Throwable $throwable) {
            DB::rollBack();
            $request->record->refresh();

            if ($throwable instanceof AuthorizationException || $throwable instanceof ModelNotFoundException) {
                return $evaluator->unchanged($request, PublicationTransitionOutcome::Unauthorized, 'publication.transition.unauthorized');
            }

            // Somebody saved the draft or the page meanwhile, or a part of it is refused: that is an answer, not a fault.
            report_if(! $throwable instanceof PageDraftSavedMeanwhileException && ! $throwable instanceof PageDraftNotPublishedException && ! $throwable instanceof ValidationException, $throwable);

            return $evaluator->unchanged($request, PublicationTransitionOutcome::Failed, 'publication.transition.persistence-failed');
        }

        if (! $result->changed()) {
            $request->record->refresh();
        }

        return $result;
    }

    private function label(Model $record): string
    {
        $value = $record->getAttribute('name');

        return is_string($value) && $value !== ''
            ? $value
            : sprintf('%s #%s', class_basename($record), (string) $record->getKey());
    }
}
