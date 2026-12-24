<?php

declare(strict_types=1);

namespace Capell\Core\Support\EditorScratchDrafts;

use Capell\Core\Models\EditorScratchDraft;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;

/** Files kept beside editor scratch drafts, each under a name that only its draft holds. */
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

            if (EditorScratchDraft::query()->whereLike('payload', '%' . basename((string) $path) . '%')->exists()) {
                continue;
            }

            if ($this->disk()->delete($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
