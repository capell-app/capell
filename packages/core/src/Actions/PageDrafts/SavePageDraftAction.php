<?php

declare(strict_types=1);

namespace Capell\Core\Actions\PageDrafts;

use Capell\Core\Events\PageDraftScheduleStopped;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** Keeps changes in the page's draft. The live page stays as it is. */
final class SavePageDraftAction
{
    use AsFake;
    use AsObject;

    private const int ATTEMPTS = 3;

    /**
     * @param  array<string, array<array-key, mixed>|null>  $parts  the parts this editor holds; null takes a part out, and parts not named stay
     * @param  string|null  $openedRevision  the draft these changes were made on, or null when the page had none
     * @return PageDraft|null null when nothing is left in the draft, which is then gone
     *
     * @throws PageDraftSavedMeanwhileException when somebody saved, published or threw away the draft since
     */
    public function handle(Model $record, Authenticatable $actor, array $parts, ?string $openedRevision): ?PageDraft
    {
        return DB::transaction(function () use ($record, $actor, $parts, $openedRevision): ?PageDraft {
            [$stored, $draft] = LockPageDraftAction::run($record, $actor, $openedRevision);
            $kept = array_filter([...($draft->parts ?? []), ...$parts], is_array(...));

            if ($kept === []) {
                $draft?->delete();

                return null;
            }

            // Opening somebody's draft and changing nothing does not make it yours.
            if ($draft instanceof PageDraft && $draft->parts === $kept) {
                return $draft;
            }

            $draft ??= new PageDraft([
                'record_type' => $stored->getMorphClass(),
                'record_id' => $stored->getKey(),
                'started_by' => $actor->getAuthIdentifier(),
            ]);

            $draft->fill([
                'site_id' => $stored->getAttribute('site_id'),
                'saved_by' => $actor->getAuthIdentifier(),
                'revision' => (string) Str::uuid(),
                'parts' => $kept,
                'saved_at' => now(),
            ]);

            // Otherwise these words would reach visitors without anybody who may publish them.
            if ($draft->goes_live_at !== null && ! PageReviewGuard::mayPublish($actor, $stored)) {
                $scheduler = $draft->scheduledBy;
                $draft->fill(['goes_live_at' => null, 'scheduled_by' => null]);
                DB::afterCommit(static fn () => event(new PageDraftScheduleStopped($stored, $scheduler, $actor)));
            }

            $draft->save();

            return $draft;
        }, self::ATTEMPTS);
    }
}
