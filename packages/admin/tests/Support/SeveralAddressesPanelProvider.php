<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Support;

use Capell\Admin\Providers\Filament\AdminPanelProvider;
use Filament\Panel;
use Override;

/** Capell's own admin, reached at more than one web address. */
final class SeveralAddressesPanelProvider extends AdminPanelProvider
{
    #[Override]
    public function panel(Panel $panel): Panel
    {
        return parent::panel($panel)->domains(['one.example.test', 'two.example.test']);
    }
}
