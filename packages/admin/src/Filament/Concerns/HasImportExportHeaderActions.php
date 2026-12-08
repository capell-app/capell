<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Concerns;

use Capell\Admin\Filament\Actions\ImportHeaderAction;
use Capell\Admin\Filament\ListKit\ListKit;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;

trait HasImportExportHeaderActions
{
    /**
     * One primary action, with Import and any other secondary actions behind a single
     * "More actions" menu.
     *
     * @param  array<int, Action|ActionGroup>  $overflow
     * @return list<Action|ActionGroup>
     */
    protected function primaryWithImportInOverflow(Action $primary, array $overflow = []): array
    {
        return ListKit::primaryWithOverflow($primary, [ImportHeaderAction::make(static::class), ...$overflow]);
    }

    /**
     * @param  array<int, mixed>  $actions
     * @return array<int, mixed>
     */
    protected function prependImportHeaderAction(array $actions): array
    {
        return [
            ImportHeaderAction::make(static::class),
            ...$actions,
        ];
    }
}
