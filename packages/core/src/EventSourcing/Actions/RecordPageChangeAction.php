<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Actions;

use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Capell\Core\EventSourcing\Support\EventSourcedRegistry;
use Capell\Core\EventSourcing\Support\PageChangeNote;
use Capell\Core\EventSourcing\Support\PageRevisionBatch;
use Capell\Core\EventSourcing\Support\PageVersionContext;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Runs a change that a package makes to what a page shows, and keeps it as one version of the page. The change need not
 * save the page: what the page held before is compared with what it holds afterwards, and a change that left everything as
 * it was adds nothing.
 *
 * What was there before is never lost. When no version has it yet, it is recorded first.
 */
final class RecordPageChangeAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly EventSourcedRegistry $registry,
        private readonly PageRevisionBatch $batch,
        private readonly PageVersionContext $context,
        private readonly RollbackService $history,
    ) {}

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $change
     * @param  (Closure(array<string, mixed>, array<string, mixed>): PageChangeNote)|null  $describe  gets the state before and after
     * @return TResult
     */
    public function handle(Model&EventSourced $page, Closure $change, ?Closure $describe = null): mixed
    {
        if (! $page->exists || ! $this->registry->isRegistered($page)) {
            return $change();
        }

        $before = $this->stateOf($page);
        $isKept = $this->history->isRecorded($page);

        return $this->batch->run(function () use ($page, $change, $describe, $before, $isKept): mixed {
            $result = $change();

            // It takes the place of whatever the change itself recorded, so one change makes one version.
            $this->batch->defer($page::class . ':' . $page->getKey(), fn () => $this->record($page, $before, $isKept, $describe));

            return $result;
        });
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  (Closure(array<string, mixed>, array<string, mixed>): PageChangeNote)|null  $describe
     */
    private function record(Model&EventSourced $page, array $before, bool $isKept, ?Closure $describe): void
    {
        $stored = $page->newQueryWithoutScopes()->whereKey($page->getKey())->first();

        if (! $stored instanceof EventSourced) {
            return;
        }

        $after = $this->stateOf($stored);

        if ($this->history->diffStates($before, $after) === []) {
            return;
        }

        $note = $describe instanceof Closure ? $describe($before, $after) : new PageChangeNote;

        DB::transaction(function () use ($stored, $before, $after, $isKept, $note): void {
            if (! $isKept) {
                $this->keep($stored, $before, new PageChangeNote((string) __('capell::message.version_kept_before_change')));
            }

            $this->keep($stored, $after, $note);
        });
    }

    /** @param  array<string, mixed>  $state */
    private function keep(Model&EventSourced $page, array $state, PageChangeNote $note): void
    {
        $this->context->run(
            PageVersionSource::Edit,
            $note->label,
            fn (): mixed => $this->context->recordingFor($page, fn () => $this->registry->aggregateFor($page)::retrieve($page->aggregateUuid())
                ->recordRevision($state)
                ->persist()),
            $note->isRestorable,
        );
    }

    /** @return array<string, mixed> */
    private function stateOf(Model&EventSourced $page): array
    {
        return PageReviewGuard::runInRecordContext($page, fn (): array => $this->registry->serializerFor($page)->capture($page));
    }
}
