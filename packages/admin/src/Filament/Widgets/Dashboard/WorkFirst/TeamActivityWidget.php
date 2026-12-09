<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Widgets\Dashboard\WorkFirst;

use Capell\Admin\Actions\Dashboard\BuildWorkFirstActivityAction;
use Capell\Admin\Contracts\CapellFilamentWidgetContract;
use Capell\Admin\Contracts\DashboardReports\ActivityTrailQueryProvider;
use Capell\Admin\Data\Dashboard\DashboardActivityItemData;
use Capell\Admin\Filament\Concerns\HasDashboardDateRange;
use Capell\Admin\Filament\Concerns\HasDashboardSkeleton;
use Capell\Admin\Filament\Concerns\WorkFirst\ChecksWorkFirstWidgetAccess;
use Capell\Admin\Filament\Concerns\WorkFirst\HasPersonalDashboardSize;
use Capell\Admin\Filament\Concerns\WorkFirst\HasStableDashboardOrder;
use Capell\Admin\Filament\Resources\Activities\ActivityResource;
use Capell\Admin\Support\Activity\ActivityPageAccess;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Override;
use Spatie\Activitylog\Models\Activity;

/** @property-read list<DashboardActivityItemData> $currentItems */
final class TeamActivityWidget extends Widget implements CapellFilamentWidgetContract
{
    use ChecksWorkFirstWidgetAccess;
    use HasDashboardDateRange;
    use HasDashboardSkeleton;
    use HasPersonalDashboardSize;
    use HasStableDashboardOrder;

    protected static string $workFirstSettingsKey = 'team_activity';

    protected string $view = 'capell-admin::widgets.dashboard.work-first-team-activity';

    #[Override]
    public static function canView(): bool
    {
        $actor = auth()->user();
        if (! self::widgetEnabled('team_activity') || $actor === null) {
            return false;
        }

        $evaluator = resolve(DashboardSiteEvaluator::class);

        return collect($evaluator->siteIds($actor))->contains(fn (int $siteId): bool => $evaluator->allows($actor, $siteId, fn (): bool => Gate::forUser($actor)->allows('viewAny', Activity::class)))
            && self::teammateHasChangedContent($actor);
    }

    /** @return list<DashboardActivityItemData> */
    #[Computed]
    public function items(): array
    {
        $items = $this->currentItems;
        $keys = array_map(static fn (DashboardActivityItemData $item): string => $item->key, $items);
        $order = $this->stableDashboardKeys($keys, $this->scopeKey());
        $byKey = array_column($items, null, 'key');

        return array_slice(array_values(array_map(static fn (string $key): DashboardActivityItemData => $byKey[$key], $order)), 0, $this->dashboardSize === 'wide' ? 8 : 5);
    }

    #[Computed]
    public function pendingItems(): int
    {
        return $this->countPendingDashboardKeys(array_map(static fn (DashboardActivityItemData $item): string => $item->key, $this->currentItems), $this->scopeKey());
    }

    /** @return list<DashboardActivityItemData> */
    #[Computed]
    public function currentItems(): array
    {
        $actor = auth()->user();

        return ! self::canView() || $actor === null ? [] : BuildWorkFirstActivityAction::run($actor, $this->getDashboardSiteId(), $this->getDashboardLanguage(), 100, $this->dashboardItemOrder);
    }

    public function activityUrl(): string
    {
        return ActivityResource::getUrl();
    }

    /**
     * A site run by one person, or one where nobody else has changed a page yet,
     * has no team activity to show, so the panel stays off the dashboard.
     */
    private static function teammateHasChangedContent(Authenticatable $actor): bool
    {
        $query = resolve(ActivityPageAccess::class)->scope(SiteAccess::forActor($actor)->scope(resolve(ActivityTrailQueryProvider::class)->build()), $actor)
            ->whereNotNull('causer_id')
            ->whereIn('event', ['created', 'updated', 'deleted'])
            ->whereIn('subject_type', [(new Page)->getMorphClass(), (new Translation)->getMorphClass()]);

        if ($actor instanceof Model) {
            $query->whereNot(fn (Builder $own): Builder => $own
                ->where('causer_type', $actor->getMorphClass())
                ->where('causer_id', $actor->getKey()));
        }

        return $query->exists();
    }

    private function scopeKey(): string
    {
        return auth()->id() . ':' . ($this->getDashboardSiteId() ?? 'all') . ':' . ($this->getDashboardLanguage() ?? 'all') . ':' . $this->dashboardSize;
    }
}
