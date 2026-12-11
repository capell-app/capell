<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Dashboard\Fixtures;

use Filament\Widgets\Widget;
use Override;

/** A package widget whose access the test can take away. */
final class SwitchableDashboardWidget extends Widget
{
    public static bool $visible = true;

    /** @var view-string */
    protected string $view = 'capell-admin::widgets.stub';

    #[Override]
    public static function canView(): bool
    {
        return self::$visible;
    }
}
