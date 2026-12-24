<?php

declare(strict_types=1);

namespace Capell\Core\Console\Commands;

use Capell\Core\Actions\Extensions\PublishExtensionFilesAction;
use Capell\Core\Support\Extensions\ExtensionFileList;
use Illuminate\Console\Command;
use Throwable;

final class PublishExtensionFilesCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'capell:extension-files
        {--list : Only note which files the active extensions need, for Site Health. Copy nothing}';

    protected $description = 'Put the public files of every active extension, and the files of the admin, in place';

    public function handle(ExtensionFileList $list): int
    {
        if ($this->option('list')) {
            $list->note($list->discover());

            return self::SUCCESS;
        }

        try {
            $copied = PublishExtensionFilesAction::run();
        } catch (Throwable $throwable) {
            $this->error($throwable->getMessage());

            return self::FAILURE;
        }

        $this->line(trans_choice('capell-core::extensions.files.copied', $copied, ['count' => $copied]));

        return self::SUCCESS;
    }
}
