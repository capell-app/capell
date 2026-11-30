<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Filament\Pages;

use Filament\Pages\Page;

final class PageSettingItsViewOnMount extends Page
{
    public int $refreshes = 0;

    public function mount(): void
    {
        $this->view = 'filament-panels::pages.page';
    }

    public function hydrate(): void
    {
        $this->view = 'filament-panels::pages.page';
    }

    public function refresh(): void
    {
        $this->refreshes++;
    }

    public function chooseOwnView(): void
    {
        $this->refreshes++;
        $this->view = 'filament-panels::pages.page';
    }
}
