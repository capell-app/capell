<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions;

use Filament\Actions\Action;
use Illuminate\Support\Facades\Blade;
use Override;

/** A small heading above the entries of one group in a menu. It is no button, and does nothing. */
final class MenuHeading extends Action
{
    #[Override]
    public function toHtml(): string
    {
        return Blade::render(
            '<x-filament::dropdown.header data-menu-heading>{{ $label }}</x-filament::dropdown.header>',
            ['label' => $this->getLabel()],
        );
    }
}
