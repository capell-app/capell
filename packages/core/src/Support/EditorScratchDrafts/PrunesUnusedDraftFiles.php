<?php

declare(strict_types=1);

namespace Capell\Core\Support\EditorScratchDrafts;

use Capell\Core\Models\EditorScratchDraft;
use Capell\Core\Models\PageDraft;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;

/** Files kept beside a person's own drafts and a page's shared one, each under a name that only its drafts hold. */
trait PrunesUnusedDraftFiles
{
    abstract private function disk(): Filesystem;

    /** Deletes the copies no draft uses any more, whichever way their draft went. */
    public function prune(?CarbonImmutable $now = null): int
    {
        // A copy this new may belong to a draft that is about to be stored.
        $before = ($now ?? CarbonImmutable::now('UTC'))->subDay()->getTimestamp();
        $deleted = 0;

        foreach ($this->disk()->allFiles(self::DIRECTORY) as $path) {
            if ($this->disk()->lastModified($path) > $before) {
                continue;
            }

            $name = '%' . basename((string) $path) . '%';

            if (EditorScratchDraft::query()->whereLike('payload', $name)->exists()) {
                continue;
            }

            if (PageDraft::query()->whereLike('parts', $name)->exists()) {
                continue;
            }

            if ($this->disk()->delete($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
