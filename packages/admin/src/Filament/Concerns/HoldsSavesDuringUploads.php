<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;

/**
 * A save that leaves before a file has arrived is a save without that file. Filament holds a form's own submit button
 * until then. The buttons in a page's header are not in the form, so `wait-for-uploads.js` holds the ones marked here.
 */
trait HoldsSavesDuringUploads
{
    /**
     * @param  array<Action | ActionGroup>  $actions
     * @return array<Action | ActionGroup>
     */
    protected function holdSavesDuringUploads(array $actions): array
    {
        foreach ($actions as $action) {
            foreach ($action instanceof ActionGroup ? $action->getFlatActions() : [$action] as $save) {
                // Leaving without saving needs no file.
                if ($save->getName() === 'cancel') {
                    continue;
                }

                $save->extraAttributes([
                    'class' => 'capell-waits-for-uploads',
                    'data-capell-waits-for-uploads' => __('capell-admin::message.wait_for_upload'),
                    'data-capell-upload-failed' => __('capell-admin::message.upload_failed'),
                ], merge: true);
            }
        }

        return $actions;
    }
}
