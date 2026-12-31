<?php

declare(strict_types=1);

namespace Capell\Core\EventSourcing\Rollback\Actions;

use Capell\Core\EventSourcing\Contracts\EventSourced;
use Capell\Core\EventSourcing\Rollback\RollbackPreviewData;
use Capell\Core\EventSourcing\Rollback\RollbackService;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Applies a rollback: re-validates, then in a single transaction restores the
 * page + its owned relations and appends a PageRolledBack event (append-only —
 * history is never rewritten). Throws RollbackBlocked if a blocking validation
 * issue is present, or if the version is partial or may be of a staged copy and
 * `acceptPartial` does not say that the person was shown so. Returns the preview that was applied.
 *
 * The web address and languages added since the version stay, unless `restoreAddress` or `removeAddedLanguages` say
 * that the person asked for the old ones. An old address that comes back is followed by a redirect from the one before.
 * A page that visitors can open stays online unless `restoreDates` says that the person asked to take it offline.
 */
final class ApplyRollbackAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly RollbackService $rollbackService,
    ) {}

    public function handle(
        Model&EventSourced $model,
        int $toVersion,
        bool $acceptPartial = false,
        bool $restoreAddress = false,
        bool $removeAddedLanguages = false,
        bool $restoreDates = false,
    ): RollbackPreviewData {
        return $this->rollbackService->apply($model, $toVersion, $acceptPartial, $restoreAddress, $removeAddedLanguages, $restoreDates);
    }
}
