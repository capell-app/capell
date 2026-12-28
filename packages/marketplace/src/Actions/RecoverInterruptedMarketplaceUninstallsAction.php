<?php

declare(strict_types=1);

namespace Capell\Marketplace\Actions;

use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Enums\MarketplaceOperationType;
use Capell\Marketplace\Jobs\RunMarketplaceUninstallAttemptJob;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Close uninstalls whose worker was killed, so that a page says what is gone instead of "running" for ever.
 *
 * The queue normally sends such a job again, and that run closes it. This is for a queue that does not: no worker, or a
 * job that was lost. An uninstall that was silent for longer than any run may take is not running any more.
 *
 * @method static void run()
 */
final class RecoverInterruptedMarketplaceUninstallsAction
{
    use AsFake;
    use AsObject;

    private const int MARGIN_SECONDS = 60;

    public static function wasInterrupted(MarketplaceInstallAttempt $attempt): bool
    {
        return $attempt->operation === MarketplaceOperationType::Uninstall
            && in_array($attempt->status, [MarketplaceInstallIntentStatus::Running, MarketplaceInstallIntentStatus::CancelRequested], true)
            && ($attempt->heartbeat_at ?? $attempt->started_at)?->isBefore(self::silentSince()) === true;
    }

    public function handle(): void
    {
        $silentSince = self::silentSince();

        MarketplaceInstallAttempt::query()
            ->where('operation', MarketplaceOperationType::Uninstall->value)
            ->whereIn('status', [MarketplaceInstallIntentStatus::Running->value, MarketplaceInstallIntentStatus::CancelRequested->value])
            ->where('started_at', '<', $silentSince)
            ->where(fn (Builder $query): Builder => $query->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', $silentSince))
            ->pluck('id')
            ->each(static function (int $attemptId): void {
                try {
                    new RunMarketplaceUninstallAttemptJob($attemptId)->failed(null);
                } catch (Throwable $throwable) {
                    // Somebody else closed it in the same moment. The page still has to open.
                    report($throwable);
                }
            });
    }

    private static function silentSince(): CarbonInterface
    {
        return now()->subSeconds(RunMarketplaceUninstallAttemptJob::jobTimeoutSeconds() + self::MARGIN_SECONDS);
    }
}
