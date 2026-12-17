<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures;

use Filament\Widgets\Widget;
use RuntimeException;

final class ThrowingMountFixtureFilamentWidget extends Widget
{
    protected string $view = 'capell-admin::widgets.stub';

    public function mount(): never
    {
        throw new RuntimeException('The mount failed.');
    }
}
