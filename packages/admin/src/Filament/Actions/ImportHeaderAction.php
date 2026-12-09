<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Capell\Admin\Data\ImportEntryData;
use Capell\Admin\Settings\AdminSettings;
use Capell\Admin\Support\ImportEntryRegistry;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;

final class ImportHeaderAction
{
    /**
     * @param  class-string  $pageClass
     */
    public static function make(string $pageClass): ActionGroup
    {
        $registry = resolve(ImportEntryRegistry::class);
        // With no importer installed for this list there is nothing to offer, so the menu stays hidden.
        $actions = array_map(
            fn (ImportEntryData $entry): Action|ActionGroup => $entry->makeAction(),
            $registry->forPage($pageClass),
        );

        return ActionGroup::make($actions)
            ->label(__('capell-admin::exchanger.import.action_label'))
            ->icon('heroicon-o-arrow-up-tray')
            ->button()
            ->color('gray')
            ->dropdownPlacement('bottom-start')
            ->visible(fn (): bool => resolve(AdminSettings::class)->enable_import_export && $actions !== []);
    }
}
