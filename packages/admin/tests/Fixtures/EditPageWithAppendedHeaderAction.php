<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Filament\Actions\Action;
use Override;

/**
 * A page editor subclass that appends its own header action, as the Events
 * package's editor does.
 */
final class EditPageWithAppendedHeaderAction extends EditPage
{
    #[Override]
    protected function getHeaderActions(): array
    {
        return [...parent::getHeaderActions(), Action::make('appendedBySubclass')->color('danger')];
    }
}
