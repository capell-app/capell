<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Pages;

use Capell\Admin\Contracts\Diagnostics\SystemHealthScreen;
use Filament\Pages\Page;
use Override;

final class SystemHealthFixturePage extends Page implements SystemHealthScreen
{
    public static bool $isVisible = false;

    #[Override]
    public static function canAccess(): bool
    {
        return self::$isVisible;
    }
}
