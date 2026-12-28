<?php

declare(strict_types=1);

namespace Capell\Marketplace\Actions;

use Capell\Core\Support\TableName;
use Capell\Marketplace\Data\MarketplaceInstallOperationsSummaryData;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildMarketplaceInstallOperationsSummaryAction
{
    use AsFake;
    use AsObject;

    private ?MarketplaceInstallOperationsSummaryData $summary = null;

    public function handle(?int $limit = 10): MarketplaceInstallOperationsSummaryData
    {
        if ($this->summary instanceof MarketplaceInstallOperationsSummaryData) {
            return $this->summary;
        }

        try {
            return $this->summary = $this->build($limit);
        } catch (QueryException $queryException) {
            // Added with Composer, but `capell:upgrade` has not made the tables yet: the screen says what to run.
            throw_if(Schema::hasTable(TableName::resolve('marketplace_install_attempts')), $queryException);

            return $this->summary = new MarketplaceInstallOperationsSummaryData(new Collection, 0, 0, 0, waitsForUpgrade: true);
        }
    }

    public function forget(): void
    {
        $this->summary = null;
    }

    private function build(?int $limit): MarketplaceInstallOperationsSummaryData
    {
        $operations = $this->operations($limit);

        // Seen in what is loaded anyway, so a dashboard asks nothing extra while nothing is wrong.
        if ($operations->contains(RecoverInterruptedMarketplaceUninstallsAction::wasInterrupted(...))) {
            RecoverInterruptedMarketplaceUninstallsAction::run();
            $operations = $this->operations($limit);
        }

        return new MarketplaceInstallOperationsSummaryData(
            operations: $operations,
            operationsCount: $this->baseQuery()->count(),
            activeCount: $this->activeQuery()->count(),
            attentionCount: $this->attentionQuery()->count(),
        );
    }

    /** @return Collection<int, MarketplaceInstallAttempt> */
    private function operations(?int $limit): Collection
    {
        return $this->baseQuery()
            ->latest()
            ->when($limit !== null, fn (Builder $query): Builder => $query->limit($limit))
            ->get();
    }

    /** @return Builder<MarketplaceInstallAttempt> */
    private function baseQuery(): Builder
    {
        return MarketplaceInstallAttempt::query()
            ->whereNull('resolved_at')
            ->where(function (Builder $query): void {
                $query
                    ->whereIn('status', $this->operationStatusValues())
                    ->orWhereIn('deployment->status', ['failed', 'unavailable']);
            });
    }

    /** @return Builder<MarketplaceInstallAttempt> */
    private function activeQuery(): Builder
    {
        return MarketplaceInstallAttempt::query()
            ->whereNull('resolved_at')
            ->whereIn('status', MarketplaceInstallIntentStatus::activeOperationValues());
    }

    /** @return Builder<MarketplaceInstallAttempt> */
    private function attentionQuery(): Builder
    {
        return MarketplaceInstallAttempt::query()
            ->whereNull('resolved_at')
            ->where(function (Builder $query): void {
                $query
                    ->whereIn('status', [
                        MarketplaceInstallIntentStatus::Failed->value,
                        MarketplaceInstallIntentStatus::TimedOut->value,
                        MarketplaceInstallIntentStatus::CancelRequested->value,
                        MarketplaceInstallIntentStatus::Cancelled->value,
                    ])
                    ->orWhereIn('deployment->status', ['failed', 'unavailable']);
            });
    }

    /** @return list<string> */
    private function operationStatusValues(): array
    {
        return [
            MarketplaceInstallIntentStatus::Queued->value,
            MarketplaceInstallIntentStatus::AwaitingDeployment->value,
            MarketplaceInstallIntentStatus::Running->value,
            MarketplaceInstallIntentStatus::CancelRequested->value,
            MarketplaceInstallIntentStatus::Failed->value,
            MarketplaceInstallIntentStatus::TimedOut->value,
            MarketplaceInstallIntentStatus::Cancelled->value,
        ];
    }
}
