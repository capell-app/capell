<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\LatePanels;

use Filament\Http\Middleware\Authenticate;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Support\Facades\Route;
use Override;
use RuntimeException;

/** A panel of the application's own, on a domain of its own, beside Capell's. */
final class StaffPanelProvider extends PanelProvider
{
    #[Override]
    public function panel(Panel $panel): Panel
    {
        throw_if(is_file(storage_path('staff-panel-broken')), RuntimeException::class, 'The staff panel cannot be made now.');

        return $panel
            ->id('staff')
            ->path('staff')
            ->domain('staff.example.test')
            ->login()
            ->pages([Dashboard::class])
            ->middleware(['web'])
            ->authMiddleware([Authenticate::class])
            ->routes(static fn (): mixed => Route::view('help', 'help')->name('help'));
    }
}
