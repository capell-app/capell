<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Actions\Sites\NotifySiteHasRetainedRecordsAction;
use Capell\Admin\Actions\ValidateForceDeleteAction;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Support\Notifications\SelectionOutcome;
use Capell\Core\Exceptions\SiteHasRetainedRecordsException;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Override;

final class ForceDeleteBulkAction extends \Filament\Actions\ForceDeleteBulkAction
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->using(static function (self $action, Collection $records): void {
            SelectionOutcome::of($action)->each($records, static function (Model $record): ?bool {
                try {
                    return $record->forceDelete();
                } catch (SiteHasRetainedRecordsException $siteHasRetainedRecordsException) {
                    NotifySiteHasRetainedRecordsAction::run($siteHasRetainedRecordsException, bulk: true);

                    // Roll back sites already deleted earlier in the selection so the selection is all or nothing.
                    throw (new Halt)->rollBackDatabaseTransaction();
                }
            });
        });
    }

    #[Override]
    public function hasDatabaseTransactions(): bool
    {
        if ($this->getSelectedRecords()->contains(fn (mixed $record): bool => $record instanceof Site)) {
            return true;
        }

        return parent::hasDatabaseTransactions();
    }

    #[Override]
    public function isConfirmationRequired(): bool
    {
        return true;
    }

    #[Override]
    public function shouldFetchSelectedRecords(): bool
    {
        return true;
    }

    #[Override]
    public function callBefore(): mixed
    {
        $livewire = $this->getLivewire();
        $validator = $livewire instanceof ValidatesDelete ? $livewire : null;

        // Records the person may not force delete are skipped, so only the rest are locked and validated.
        $records = $this->getIndividuallyAuthorizedSelectedRecords();

        // Lock sites in stable order before checking dependencies and deleting.
        foreach ($records->filter(fn (mixed $record): bool => $record instanceof Site)->sortBy(fn (Site $site): int => (int) $site->getKey()) as $site) {
            SiteAccess::current()->query(Site::class)->withTrashed()->whereKey($site->getKey())->lockForUpdate()->firstOrFail();
        }

        // Validate the whole selection before deleting any of its records.
        foreach ($records as $record) {
            if (! ValidateForceDeleteAction::run($record, $validator)) {
                $this->halt();
            }
        }

        return parent::callBefore();
    }
}
