<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Support\PageDrafts\KeptPageForm;
use Capell\Admin\Support\PageDrafts\PageFormDraftPart;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\PageDraft;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
 * somebody whose changes wait for a review. That is decided once: all of them are marked, and never looked at again.
 */
final class AdoptAutosaveAsPageDraftAction
{
    use AsFake;
    use AsObject;

    public function handle(Model $record): void
    {
        if (PageReviewGuard::isStagedCopy($record) || $this->unmarked($this->autosaves($record)->get())->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($record): void {
            $record->newQueryWithoutScopes()->whereKey($record->getKey())->lockForUpdate()->value($record->getKeyName());

            $autosaves = $this->unmarked($this->autosaves($record)->latest('saved_at')->lockForUpdate()->get());
            $autosave = PageDraft::of($record, lock: true) instanceof PageDraft
                ? null
                : $autosaves->first(fn (EditorScratchDraft $autosave): bool => $this->maySharePageDraft($autosave, $record));

            $autosaves->reject(static fn (EditorScratchDraft $other): bool => $other->is($autosave))->each($this->mark(...));

            if (! $autosave instanceof EditorScratchDraft) {
                return;
            }

            $draft = [
                'site_id' => $record->getAttribute('site_id'),
                'record_type' => $record->getMorphClass(),
                'record_id' => $record->getKey(),
                'started_by' => $autosave->user_id,
                'saved_by' => $autosave->user_id,
                'revision' => (string) Str::uuid(),
                // Named in the form too: the columns above forget somebody whose account is deleted.
                'parts' => [PageFormDraftPart::KEY => [...$autosave->payload, KeptPageForm::WRITERS_KEY => [(string) $autosave->user_id]]],
                // Autosaves keep their time in UTC, whatever the site's own time zone is.
                'saved_at' => CarbonImmutable::parse((string) $autosave->getRawOriginal('saved_at'), 'UTC')->setTimezone(now()->getTimezone()),
            ];
            PageDraft::query()->create($draft);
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

    /**
     * @param  Collection<int, EditorScratchDraft>  $autosaves
     * @return Collection<int, EditorScratchDraft>
     */
    private function unmarked(Collection $autosaves): Collection
    {
        return $autosaves->reject(static fn (EditorScratchDraft $autosave): bool => ! is_array($autosave->payload) || isset($autosave->payload[KeptPageForm::MADE_HERE_KEY]))->values();
    }

    private function mark(EditorScratchDraft $autosave): void
    {
        $payload = [...$autosave->payload, KeptPageForm::MADE_HERE_KEY => KeptPageForm::MADE_BEFORE];

        $autosave->forceFill(['payload' => $payload, 'content_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR))])->save();
    }

    private function maySharePageDraft(EditorScratchDraft $autosave, Model $record): bool
    {
        $person = Auth::getProvider()->retrieveById($autosave->user_id);

        return $person instanceof Authenticatable
            && Gate::forUser($person)->allows('update', $record)
            && ! PageReviewGuard::requiresReview($person, $record);
    }
}
