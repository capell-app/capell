<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard\WorkFirst;

use Capell\Admin\Actions\Dashboard\BuildDashboardContentTilesAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Data\Dashboard\DashboardContentCountData;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Filament\Concerns\HasDashboardSkeleton;
use Capell\Admin\Filament\Concerns\WorkFirst\ChecksWorkFirstWidgetAccess;
use Capell\Admin\Filament\Concerns\WorkFirst\HasPersonalDashboardSize;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Filament\Widgets\Widget;
use Livewire\Attributes\Computed;
use Override;

final class ContentStatusWidget extends Widget implements CapellFilamentWidgetContract
{
    use ChecksWorkFirstWidgetAccess;
    use HasDashboardDateRange;
    use HasDashboardSkeleton;
    use HasPersonalDashboardSize;

    protected static string $workFirstSettingsKey = 'content_status';

    protected string $view = 'capell-admin::widgets.dashboard.work-first-content-status';

    #[Override]
    public static function canView(): bool
    {
        // A panel with nothing to count is left off the dashboard rather than shown empty.
        return self::widgetEnabled('content_status')
            && (PageResource::canViewAny()
                || iterator_count(app()->tagged(DashboardContentCountContributor::TAG)) > 0
                || self::reviewAvailable());
    }

    /** @return list<DashboardContentCountData> */
    #[Computed]
    public function tiles(): array
    {
        $actor = auth()->user();

        return $actor === null || ! self::canView() ? [] : resolve(BuildDashboardContentTilesAction::class)->handle($actor, $this->getDashboardSiteId(), $this->getDashboardLanguage());
    }

    private static function reviewAvailable(): bool
    {
        $actor = auth()->user();
        if ($actor === null) {
            return false;
        }

        $review = resolve(DashboardApprovalsDataProvider::class)->build($actor, null, 0);

        return $review->available && $review->canReview;
    }
}
