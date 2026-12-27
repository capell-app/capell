<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Holds staged copies of a page as Publishing Studio does: under the page's uuid, with their rows hidden outside their
 * workspace. Inside it the rest of the site can be seen too, though not the live page the copy stands in for.
 */
final class StagedPageCopies
{
    /** The rows of a page, and the column that names it. */
    private const array ROWS = [Page::class => 'id', Translation::class => 'translatable_id', PageUrl::class => 'pageable_id'];

    /** Whether a workspace can be entered, which Publishing Studio only does for someone who may use it. */
    public bool $canBeEntered = true;

    private int $workspace = 0;

    private readonly bool $isTransactionLost;

    /** @var array<int, list<int>> the live pages with a copy, by workspace */
    private array $staged = [];

    /** @var array<class-string, mixed> */
    private readonly array $scopes;

    public function __construct()
    {
        foreach (array_keys(self::ROWS) as $model) {
            $table = (new $model)->getTable();

            Schema::hasColumn($table, 'workspace_id')
                || Schema::table($table, fn (Blueprint $table) => $table->unsignedBigInteger('workspace_id')->default(0));
        }

        // MySQL ends the test's transaction when a column is added, and keeps what the test made before it.
        $this->isTransactionLost = ! DB::getPdo()->inTransaction();
        $this->isTransactionLost && DB::getPdo()->beginTransaction();

        $this->scopes = Model::getAllGlobalScopes();

        foreach (self::ROWS as $model => $page) {
            $model::addGlobalScope('staged-page-copies', fn (Builder $query): Builder => $query->where(fn (Builder $visible): Builder => $visible
                ->where($query->qualifyColumn('workspace_id'), $this->workspace)
                ->orWhere(fn (Builder $live): Builder => $live
                    ->where($query->qualifyColumn('workspace_id'), 0)
                    ->whereNotIn($query->qualifyColumn($page), $this->staged[$this->workspace] ?? []))));
            $model::creating(fn (Model $row): Model => $row->setAttribute('workspace_id', $this->workspace));
        }

        app()->instance(PageReviewGuard::HANDLER, $this);
    }

    /** Global scopes outlive a test, and so do the columns and rows that MySQL kept: the next test builds its database again. */
    public function end(): void
    {
        Model::setAllGlobalScopes($this->scopes);

        if ($this->isTransactionLost) {
            RefreshDatabaseState::$migrated = false;
        }
    }

    public function stage(Page $page, int $workspace): Page
    {
        $place = [$page->getParentIdName(), $page->getLftName(), $page->getRgtName()];
        $copy = $page->replicate()->forceFill([...$page->only(['uuid', ...$place]), 'workspace_id' => $workspace]);
        $copy->saveQuietly();
        $this->staged[$workspace][] = (int) $page->getKey();

        foreach ($page->translations()->get() as $translation) {
            $translation->replicate()->forceFill(['translatable_id' => $copy->getKey(), 'workspace_id' => $workspace])->saveQuietly();
        }

        foreach ($page->pageUrls()->get() as $pageUrl) {
            $pageUrl->replicate()->forceFill(['pageable_id' => $copy->getKey(), 'workspace_id' => $workspace])->saveQuietly();
        }

        return $copy;
    }

    /** @return array<string, mixed> what a version of the record would hold now */
    public function stateOf(Page $record): array
    {
        return $this->runInRecordContext($record, function () use ($record): array {
            $stored = Page::query()->whereKey($record->getKey())->sole();

            return $stored->eventSourcedSerializer()->capture($stored);
        });
    }

    public function stageForReview(): bool
    {
        return true;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function runInRecordContext(Model $record, callable $callback): mixed
    {
        $before = $this->workspace;
        $this->workspace = $this->canBeEntered ? (int) $record->getAttribute('workspace_id') : $before;

        try {
            return $callback();
        } finally {
            $this->workspace = $before;
        }
    }
}
