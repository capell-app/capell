<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Core\Actions\PageDrafts\LockPageDraftAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Exceptions\PageDraftNotPublishedException;
use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Puts the drafts live whose date has come, each with the rights of whoever chose the date. A draft that cannot go
 * live stays as it is, loses its date, and that person is told.
 *
 * @method static int run()
 */
final class PublishDuePageDraftsAction
{
    use AsFake;
    use AsObject;

    /** After this long a problem that did not go away is no longer tried again. */
    private const int GIVES_UP_AFTER_MINUTES = 60;

    /** The transaction here is around the one in PublishPageDraftAction, which cannot be tried again on its own then. */
    private const int ATTEMPTS = 3;

    /** @return int how many went live */
    public function handle(): int
    {
        $published = 0;

        foreach (PageDraft::query()->whereNotNull('goes_live_at')->where('goes_live_at', '<=', now())->oldest('goes_live_at')->orderBy('id')->pluck('id') as $id) {
            $draft = PageDraft::query()->with('scheduledBy')->find($id);
            if (! $draft instanceof PageDraft) {
                continue;
            }

            if (! $draft->isDue()) {
                continue;
            }

            $published += $this->publish($draft) ? 1 : 0;
        }

        return $published;
    }

    private function publish(PageDraft $draft): bool
    {
        $record = $this->recordOf($draft);
        $person = $draft->scheduledBy;

        // Its extension is switched off: the draft waits with it.
        if (! $record instanceof Model || ! $record instanceof Publishable) {
            return false;
        }

        // Otherwise it would go live the minute somebody takes the page out of the bin, however much later.
        if ($record->trashed()) {
            $this->stop($draft, $record, (string) __('capell-admin::page_saving.schedule_in_bin'));

            return false;
        }

        if (! $person instanceof User) {
            $this->stop($draft, $record, (string) __('capell-admin::page_saving.schedule_nobody'));

            return false;
        }

        try {
            $this->as($person, $record, function () use ($draft, $record, $person): void {
                throw_unless(PageReviewGuard::mayPublish($person, $record), PageDraftNotPublishedException::class, (string) __('capell-admin::page_saving.schedule_nobody'));
                throw_unless($record->publishVisibilityState() === PublishVisibilityStateEnum::published, PageDraftNotPublishedException::class, (string) __('capell-admin::page_saving.schedule_not_live'));

                DB::transaction(static function () use ($draft, $record, $person): void {
                    [, $due] = LockPageDraftAction::run($record, $person, $draft->revision, writesPage: true);

                    // Somebody took the date away, or chose a later one, after this run found the draft.
                    throw_unless($due instanceof PageDraft && $due->isDue(), PageDraftSavedMeanwhileException::class, $due);

                    PublishPageDraftAction::run($record, $person, $draft->revision);
                }, self::ATTEMPTS);
            });

            return true;
        } catch (PageDraftSavedMeanwhileException) {
            // Somebody saved or published it this moment. The next run looks at what there is then.
            return false;
        } catch (PageDraftNotPublishedException|AuthorizationException|ModelNotFoundException $exception) {
            $this->stop($draft, $record, $exception instanceof PageDraftNotPublishedException
                ? $exception->getMessage()
                : (string) __('capell-admin::page_saving.schedule_nobody'));
        } catch (ValidationException $exception) {
            $this->stop($draft, $record, implode(' ', array_merge(...array_values($exception->errors()))));
        } catch (Throwable $throwable) {
            report($throwable);

            // A busy database, for example, is better in a minute.
            if ($draft->goes_live_at?->lt(now()->subMinutes(self::GIVES_UP_AFTER_MINUTES)) === true) {
                $this->stop($draft, $record, (string) __('capell-admin::page_saving.schedule_problem'));
            }
        }

        return false;
    }

    /** The page as the job finds it, whichever site it is of, also one in the bin. */
    private function recordOf(PageDraft $draft): ?Model
    {
        $class = Relation::getMorphedModel($draft->record_type) ?? $draft->record_type;

        return is_a($class, Model::class, true) ? $class::query()->withoutGlobalScope(SoftDeletingScope::class)->find($draft->record_id) : null;
    }

    /** @param  callable(): void  $publish */
    private function as(User $person, Model $record, callable $publish): void
    {
        $before = Auth::user();
        Auth::setUser($person);

        try {
            PermissionTeamContext::run($record->getAttribute('site_id'), static fn () => $publish(), $person);
        } finally {
            $before instanceof Authenticatable ? Auth::setUser($before) : Auth::forgetUser();
        }
    }

    private function stop(PageDraft $draft, Model $record, string $reason): void
    {
        $stopped = DB::transaction(static fn (): int => PageDraft::query()
            ->whereKey($draft->getKey())
            ->where('revision', $draft->revision)
            ->where('goes_live_at', $draft->goes_live_at)
            ->update(['goes_live_at' => null, 'scheduled_by' => null]));

        if ($stopped === 1) {
            TellPageDraftScheduleStoppedAction::run($record, $draft->scheduledBy, (string) __('capell-admin::page_saving.schedule_stopped_failed', ['reason' => $reason]));
        }
    }
}
