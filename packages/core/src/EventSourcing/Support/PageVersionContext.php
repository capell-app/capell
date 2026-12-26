<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Support;

use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * The provenance applied to page versions recorded inside a callback. Import
 * and package publish flows wrap their saves in {@see self::run()} so the
 * versions they create are labelled with where they came from. Outside a run,
 * versions are ordinary edits.
 */
final class PageVersionContext
{
    private ?PageVersionSource $source = null;

    private ?string $label = null;

    private ?int $workspaceId = null;

    private bool $isRestorable = true;

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @param  bool  $isRestorable  false for a version that must not be offered to go back to
     * @return TResult
     */
    public function run(PageVersionSource $source, ?string $label, Closure $callback, bool $isRestorable = true): mixed
    {
        $previousSource = $this->source;
        $previousLabel = $this->label;
        $wasRestorable = $this->isRestorable;

        $this->source = $source;
        $this->label = $label;
        $this->isRestorable = $isRestorable;

        try {
            return $callback();
        } finally {
            $this->source = $previousSource;
            $this->label = $previousLabel;
            $this->isRestorable = $wasRestorable;
        }
    }

    /**
     * Records versions as those of this row. A page and its staged copies share one line of versions, and
     * only this tells whose words a version holds. A copy's words are only visible in its workspace, which an
     * editor action has left by the time its version is recorded.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function recordingFor(Model $record, Closure $callback): mixed
    {
        $previousWorkspaceId = $this->workspaceId;
        $this->workspaceId = (int) ($record->getAttributes()['workspace_id'] ?? 0);

        try {
            return PageReviewGuard::runInRecordContext($record, $callback);
        } finally {
            $this->workspaceId = $previousWorkspaceId;
        }
    }

    public function source(): ?PageVersionSource
    {
        return $this->source;
    }

    public function label(): ?string
    {
        return $this->label;
    }

    public function isRestorable(): bool
    {
        return $this->isRestorable;
    }

    /** The workspace of the row being recorded, 0 for the page itself, or null when nobody said. */
    public function workspaceId(): ?int
    {
        return $this->workspaceId;
    }
}
