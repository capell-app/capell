<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard\Fixtures;

use Filament\Widgets\Widget;
use Override;

/** A package's Getting started list, pinned to the top of the Setup region, whose steps the test can finish. */
final class GettingStartedDashboardWidget extends Widget
{
    public static bool $stepsLeft = true;

    protected static ?int $sort = -1;

    protected static bool $isLazy = false;

    /** @var view-string */
    protected string $view = 'capell-admin::widgets.stub';

    #[Override]
    public static function canView(): bool
    {
        return self::$stepsLeft;
    }
}
