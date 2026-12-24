<?php

declare(strict_types=1);

namespace Capell\Core\Actions\EditorScratchDrafts;

use Capell\Core\Actions\PageDrafts\PrunePageDraftsAction;
use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftImages;
use Capell\Core\Support\EditorScratchDrafts\EditorDraftUploads;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class PruneEditorScratchDraftsAction
{
    use AsFake;
    use AsObject;

    public function handle(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now('UTC');

        $pruned = EditorScratchDraft::query()
            ->where('expires_at', '<=', $now)
            ->delete();

        PrunePageDraftsAction::run();
        resolve(EditorDraftImages::class)->prune($now);
        resolve(EditorDraftUploads::class)->prune($now);

        return $pruned;
    }
}
