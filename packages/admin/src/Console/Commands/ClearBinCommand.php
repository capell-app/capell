<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands;

use Capell\Admin\Actions\ClearBinAction;
use Illuminate\Console\Command;

final class ClearBinCommand extends Command
{
    protected $description = 'Delete for good what has been in the bin longer than the configured number of days, a portion at a time';

    protected $hidden = true;

    protected $signature = 'capell:clear-bin';

    public function handle(): int
    {
        ['cleared' => $cleared, 'kept' => $kept, 'failed' => $failed] = ClearBinAction::run();

        $this->info(sprintf('Cleared %d, kept %d that are still needed, failed %d.', $cleared, $kept, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
