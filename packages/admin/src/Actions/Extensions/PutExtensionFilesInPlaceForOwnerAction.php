<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Extensions;

use Capell\Core\Actions\Extensions\PutExtensionFilesInPlaceAction;
use Filament\Notifications\Notification;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Puts the files of the active extensions in place after a change in the panel, and tells the person who made it the
 * command that finishes the work when it fails.
 *
 * @method static void run()
 */
final class PutExtensionFilesInPlaceForOwnerAction
{
    use AsFake;
    use AsObject;

    public function handle(): void
    {
        if (PutExtensionFilesInPlaceAction::run()) {
            return;
        }

        Notification::make('extension-files-failed')
            ->title(__('capell-admin::message.extension_files_failed'))
            ->body(__('capell-admin::message.extension_files_failed_body', ['command' => PutExtensionFilesInPlaceAction::COMMAND]))
            ->warning()
            ->persistent()
            ->send();
    }
}
