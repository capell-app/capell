<?php

declare(strict_types=1);

namespace Capell\Core\Actions\PageDrafts;

use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The one check before a page's draft is saved, thrown away or published. The page's row is locked, so two people
 * take turns, and the draft must still be the one this person opened.
 */
final class LockPageDraftAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  string|null  $openedRevision  null when the page had no draft
     * @return array{Model, PageDraft|null} the record as it is stored now, and its draft
     *
     * @throws AuthorizationException
     * @throws PageDraftSavedMeanwhileException
     */
    public function handle(Model $record, Authenticatable $actor, ?string $openedRevision): array
    {
        // The lock comes first. Reading who may do this fixes what the transaction sees, and MariaDB from 11.6.2 on refuses
        // to lock a row that somebody changed since.
        $record::query()->withoutGlobalScopes()->whereKey($record->getKey())->toBase()->lockForUpdate()->value($record->getKeyName());

        $stored = SiteAccess::forActor($actor)->query($record::class)->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

        Gate::forUser($actor)->authorize('update', $stored);

        // Changes that wait for a review are kept in the copy that is reviewed, never in the draft a publisher publishes.
        if (PageReviewGuard::isStagedCopy($stored) || PageReviewGuard::requiresReview($actor, $stored)) {
            throw new AuthorizationException((string) __('capell::message.page_change_needs_review'));
        }

        $draft = PageDraft::of($stored, lock: true);

        throw_if($draft?->revision !== $openedRevision, PageDraftSavedMeanwhileException::class, $draft);

        return [$stored, $draft];
    }
}
