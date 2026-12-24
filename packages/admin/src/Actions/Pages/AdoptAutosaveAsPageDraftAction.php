<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Before pages had one draft, the page form kept one for each person. The newest of them becomes the page's draft
 * the first time somebody opens the page. The others stay with the people who wrote them, and so do the words of
 * somebody whose changes wait for a review.
 */
final class AdoptAutosaveAsPageDraftAction
{
    use AsFake;
    use AsObject;

    public function handle(Model $record): void
    {
        if (PageReviewGuard::isStagedCopy($record) || $this->autosaves($record)->doesntExist()) {
            return;
        }

        DB::transaction(function () use ($record): void {
            $record->newQueryWithoutScopes()->whereKey($record->getKey())->lockForUpdate()->value($record->getKeyName());

            if (PageDraft::of($record, lock: true) instanceof PageDraft) {
                return;
            }

            $autosave = $this->autosaves($record)->latest('saved_at')->lockForUpdate()->get()
                ->first(fn (EditorScratchDraft $autosave): bool => $this->maySharePageDraft($autosave, $record));

            if (! $autosave instanceof EditorScratchDraft) {
                return;
            }

            PageDraft::query()->create([
                'site_id' => $record->getAttribute('site_id'),
                'record_type' => $record->getMorphClass(),
                'record_id' => $record->getKey(),
                'started_by' => $autosave->user_id,
                'saved_by' => $autosave->user_id,
                'revision' => (string) Str::uuid(),
                'parts' => [PageFormDraftPart::KEY => $autosave->payload],
                // Autosaves keep their time in UTC, whatever the site's own time zone is.
                'saved_at' => CarbonImmutable::parse((string) $autosave->getRawOriginal('saved_at'), 'UTC')->setTimezone(now()->getTimezone()),
            ]);
            $autosave->delete();
        });
    }

    /** @return Builder<EditorScratchDraft> */
    private function autosaves(Model $record): Builder
    {
        return EditorScratchDraft::query()
            ->where('record_type', $record->getMorphClass())
            ->where('record_id', $record->getKey())
            ->where('context', 'page-editor')
            ->where('expires_at', '>', now('UTC'));
    }

    private function maySharePageDraft(EditorScratchDraft $autosave, Model $record): bool
    {
        $person = Auth::getProvider()->retrieveById($autosave->user_id);

        return $person instanceof Authenticatable
            && Gate::forUser($person)->allows('update', $record)
            && ! PageReviewGuard::requiresReview($person, $record);
    }
}
