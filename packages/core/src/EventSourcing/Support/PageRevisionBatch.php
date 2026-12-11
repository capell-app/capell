<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Support;

use Capell\Core\Events\PageSaved;
use Closure;
use Throwable;

/**
 * Collects the page versions that one editor action would record and records
 * one per page when the action ends.
 *
 * Saving a page fires {@see PageSaved} more than once: the
 * model saves, then the authoring flow saves translations and addresses, then
 * publishing records its history. Each used to add a version, so one Save made
 * two or three entries seconds apart. Inside {@see self::run()} each page keeps
 * only its latest pending recording, which captures the page as it stands when
 * the action finishes. Outside a run, versions are recorded at once as before.
 */
final class PageRevisionBatch
{
    private int $depth = 0;

    /** @var array<string, Closure(): void> */
    private array $pending = [];

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function run(Closure $callback): mixed
    {
        $this->depth++;

        try {
            $result = $callback();
        } catch (Throwable $throwable) {
            $this->depth--;

            if ($this->depth === 0) {
                $this->pending = [];
            }

            throw $throwable;
        }

        $this->depth--;

        if ($this->depth === 0) {
            $pending = $this->pending;
            $this->pending = [];

            foreach ($pending as $record) {
                $record();
            }
        }

        return $result;
    }

    /**
     * Holds the recording until the outermost run ends, replacing any earlier
     * one for the same page. Returns false outside a run, where the caller
     * records at once.
     *
     * @param  Closure(): void  $record
     */
    public function defer(string $key, Closure $record): bool
    {
        if ($this->depth === 0) {
            return false;
        }

        unset($this->pending[$key]);
        $this->pending[$key] = $record;

        return true;
    }

    /**
     * Drops every pending recording, for an action that ended without saving.
     */
    public function discard(): void
    {
        $this->pending = [];
    }
}
