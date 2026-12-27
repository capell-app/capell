<?php

declare(strict_types=1);

namespace Capell\Admin\Console\Commands;

use Capell\Admin\Actions\Pages\PublishDuePageDraftsAction;
use Illuminate\Console\Command;

final class PublishDuePageDraftsCommand extends Command
{
    protected $description = 'Put the page drafts live whose date has come';

    protected $hidden = true;

    protected $signature = 'capell:publish-due-page-drafts';

    public function handle(): int
    {
        PublishDuePageDraftsAction::run();

        return self::SUCCESS;
    }
}
