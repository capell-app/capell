<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Filament\Pages;

use Filament\Pages\Page;
use Illuminate\Contracts\View\View;
use Override;

final class PageRenderingItsOwnView extends Page
{
    #[Override]
    public function render(): View
    {
        return view('filament-panels::pages.page');
    }
}
