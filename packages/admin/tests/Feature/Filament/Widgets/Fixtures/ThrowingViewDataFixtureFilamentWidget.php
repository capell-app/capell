<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures;

use Filament\Widgets\Widget;
use Override;
use RuntimeException;

final class ThrowingViewDataFixtureFilamentWidget extends Widget
{
    protected string $view = 'capell-admin::widgets.stub';

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        throw new RuntimeException('The view data failed.');
    }
}
