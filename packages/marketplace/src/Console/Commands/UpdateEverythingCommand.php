<?php

declare(strict_types=1);

namespace Capell\Marketplace\Console\Commands;

use Capell\Marketplace\Actions\UpdateEverything\RunUpdateEverythingAction;
use Capell\Marketplace\Data\UpdateEverythingRunData;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingStore;
use Illuminate\Console\Command;

/** Takes up an update that was started on the Upgrade page and stopped or failed. */
final class UpdateEverythingCommand extends Command
{
    protected $signature = 'capell:update-everything
        {--continue : Take up the update that stopped. One that failed fetches the newest versions first}
        {--scheduled : Only when its process has died, or somebody asked for it on the Upgrade page}';

    protected $description = 'Take up an update of Core and all extensions that was started on the Upgrade page';

    protected $hidden = true;

    public static function hasWork(UpdateEverythingStore $store): bool
    {
        $run = $store->read();

        return match ($run?->status) {
            UpdateEverythingStatus::Running => $store->hasStopped($run),
            // Whoever opened the site by hand after asking has it in use, so it is not closed again behind their back.
            UpdateEverythingStatus::Closed => $run->continueRequested && app()->isDownForMaintenance(),
            default => false,
        };
    }

    public function handle(UpdateEverythingStore $store): int
    {
        if ($this->option('scheduled') && ! self::hasWork($store)) {
            return self::SUCCESS;
        }

        if (! $this->option('continue') && ! $this->option('scheduled')) {
            $this->components->info(__('capell-marketplace::update_everything.command_start'));

            return self::FAILURE;
        }

        $run = $store->read();

        if (! $run instanceof UpdateEverythingRunData || ! in_array($run->status, [UpdateEverythingStatus::Running, UpdateEverythingStatus::Closed], true)) {
            $this->components->info(__('capell-marketplace::update_everything.command_nothing'));

            return self::SUCCESS;
        }

        if ($store->someoneIsWorking()) {
            $this->components->warn(__('capell-marketplace::update_everything.command_busy'));

            return self::FAILURE;
        }

        RunUpdateEverythingAction::run($run->id);
        $run = $store->read();
        $finished = $run?->status === UpdateEverythingStatus::Succeeded;

        if ($finished) {
            $this->components->info(__('capell-marketplace::update_everything.succeeded_title'));

            return self::SUCCESS;
        }

        $this->components->error(__('capell-marketplace::update_everything.failures.' . ($run->reason ?? 'unknown')));
        $this->line((string) $run?->detail);

        return self::FAILURE;
    }
}
