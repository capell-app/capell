<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Feature\Filament\Widgets\Fixtures;

use Filament\Widgets\StatsOverviewWidget;
use Override;
use RuntimeException;

final class ThrowingFixtureFilamentWidget extends StatsOverviewWidget
{
    protected ?string $pollingInterval = null;

    #[Override]
    protected function getStats(): array
    {
        throw new RuntimeException('The outside service is down.');
    }
}
