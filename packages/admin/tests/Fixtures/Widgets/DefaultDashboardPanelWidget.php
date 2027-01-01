<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Widgets;

use Filament\Widgets\Widget;
use Illuminate\Contracts\View\View;
use Override;

final class DefaultDashboardPanelWidget extends Widget
{
    public static bool $allowed = true;

    protected static bool $isLazy = false;

    #[Override]
    public static function canView(): bool
    {
        return self::$allowed;
    }

    #[Override]
    public function render(): View
    {
        return view('capell-admin::components.blank-placeholder');
    }
}
