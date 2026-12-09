<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard\WorkFirst;

use Capell\Admin\Filament\Concerns\HasDashboardSkeleton;
use Override;

final class PopularPagesWidget extends PageRankingWidget
{
    use HasDashboardSkeleton;

    #[Override]
    public function isRising(): bool
    {
        return false;
    }

    #[Override]
    protected static function widgetKey(): string
    {
        return 'popular_pages';
    }
}
