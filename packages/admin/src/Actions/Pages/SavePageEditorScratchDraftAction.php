<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Data\Pages\PageEditorLockRequestData;
use Capell\Admin\Data\Pages\PageEditorScratchDraftInputData;
use Capell\Admin\Data\Pages\PageEditorScratchDraftResultData;
use Capell\Admin\Enums\PageEditorLockOperation;
use Capell\Admin\Enums\PageEditorScratchDraftStatus;
use Capell\Core\Actions\EditorScratchDrafts\SaveEditorScratchDraftAction;
use Capell\Core\Casts\OrderedJson;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class SavePageEditorScratchDraftAction
{
    use AsFake;
    use AsObject;

    public function handle(PageEditorScratchDraftInputData $input): PageEditorScratchDraftResultData
    {
        if (! $input->user instanceof Authenticatable) {
            return new PageEditorScratchDraftResultData(PageEditorScratchDraftStatus::Unauthenticated);
        }

        if (Gate::forUser($input->user)->denies('update', $input->page)) {
            return new PageEditorScratchDraftResultData(PageEditorScratchDraftStatus::Unauthorized);
        }

        if (SaveEditorScratchDraftAction::isTooLarge($input->payload)) {
            return new PageEditorScratchDraftResultData(PageEditorScratchDraftStatus::TooLarge);
        }

        // Asked before the transaction starts, so that the lock is the first thing in it: see LockPageDraftAction.
        $page = SiteAccess::forActor($input->user)->query($input->page::class)->whereKey($input->page->getKey())->lockForUpdate();

        return $input->page->getConnection()->transaction(function () use ($input, $page): PageEditorScratchDraftResultData {
            $page->firstOrFail();

            return $this->saveLocked($input);
        });
    }

    private function saveLocked(PageEditorScratchDraftInputData $input): PageEditorScratchDraftResultData
    {
        if (! $input->user instanceof Authenticatable) {
            return new PageEditorScratchDraftResultData(PageEditorScratchDraftStatus::Unauthenticated);
        }

        $lock = ResolvePageEditorLockAction::run(new PageEditorLockRequestData(
            record: $input->page,
            user: $input->user,
            operation: PageEditorLockOperation::Inspect,
        ));

        if ($lock->isBlocked()) {
            return new PageEditorScratchDraftResultData(PageEditorScratchDraftStatus::Locked);
        }

        if ($input->context !== 'page-editor' && $input->expectedRevision !== null) {
            $unchanged = SiteAccess::forActor($input->user)->query(EditorScratchDraft::class)
                ->where($this->identity($input, $input->user))
                ->where('revision', $input->expectedRevision)
                ->where('content_hash', hash('sha256', json_encode($input->payload, JSON_THROW_ON_ERROR)))
                ->first();

            if ($unchanged instanceof EditorScratchDraft) {
                $unchanged->expires_at = CarbonImmutable::now('UTC')->addMinutes(SaveEditorScratchDraftAction::KEPT_TTL_MINUTES);
                $unchanged->save();

                return new PageEditorScratchDraftResultData(PageEditorScratchDraftStatus::Saved, 0, $input->expectedRevision);
            }
        }

        if ($input->context === 'page-editor') {
            $draft = SaveEditorScratchDraftAction::run(
                record: $input->page,
                user: $input->user,
                locale: $input->locale,
                context: $input->context,
                payload: $input->payload,
                ttlMinutes: SaveEditorScratchDraftAction::KEPT_TTL_MINUTES,
            );

            return new PageEditorScratchDraftResultData(PageEditorScratchDraftStatus::Saved, 1, $draft->revision);
        }

        $identity = $this->identity($input, $input->user);
        $hash = hash('sha256', json_encode($input->payload, JSON_THROW_ON_ERROR));
        $revision = (string) Str::uuid();
        $now = CarbonImmutable::now('UTC');
        $values = [
            'payload' => OrderedJson::encode($input->payload),
            'content_hash' => $hash,
            'revision' => $revision,
            'previous_revision' => $input->expectedRevision,
            'saved_at' => $now,
            'expires_at' => $now->addMinutes(SaveEditorScratchDraftAction::KEPT_TTL_MINUTES),
            'updated_at' => $now,
        ];
        if ($input->expectedRevision === null) {
            $affected = SiteAccess::forActor($input->user)->query(EditorScratchDraft::class)->insertOrIgnore([...$identity, ...$values, 'created_at' => $now]);
        } else {
            $affected = SiteAccess::forActor($input->user)->query(EditorScratchDraft::class)->where($identity)->where('revision', $input->expectedRevision)->update($values);
        }

        if ($affected === 0) {
            $committed = SiteAccess::forActor($input->user)->query(EditorScratchDraft::class)->where($identity)
                ->where('previous_revision', $input->expectedRevision)->where('content_hash', $hash)->first();
            if ($committed instanceof EditorScratchDraft && $committed->revision !== null) {
                return new PageEditorScratchDraftResultData(PageEditorScratchDraftStatus::Saved, 0, $committed->revision);
            }
        }

        return new PageEditorScratchDraftResultData(
            status: $affected === 1 ? PageEditorScratchDraftStatus::Saved : PageEditorScratchDraftStatus::Conflict,
            affectedRows: $affected,
            revision: $affected === 1 ? $revision : null,
        );
    }

    /** @return array<string, mixed> */
    private function identity(PageEditorScratchDraftInputData $input, Authenticatable $user): array
    {
        return [
            'user_id' => $user->getAuthIdentifier(),
            'site_id' => $input->page->site_id,
            'locale' => $input->locale,
            'record_type' => $input->page->getMorphClass(),
            'record_id' => $input->page->getKey(),
            'context' => $input->context,
        ];
    }
}
