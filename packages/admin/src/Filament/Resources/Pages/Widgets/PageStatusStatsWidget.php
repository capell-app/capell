<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\Widgets;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Support\Facades\Cache;
use Override;

/**
 * Draft, scheduled and published page counts above the Pages list. Each stat
 * opens the list filtered to those pages.
 */
final class PageStatusStatsWidget extends StatsOverviewWidget
{
    public const int CACHE_SECONDS = 60;

    /** The listing's resource, so Articles or Events count their own pages. */
    public ?string $resource = null;

    protected static bool $isLazy = true;

    protected ?string $pollingInterval = null;

    /** @return array<int, Stat> */
    #[Override]
    protected function getStats(): array
    {
        $counts = $this->counts();

        return [
            $this->stat(PublishVisibilityStateEnum::draft, __('capell-admin::table.page_status_draft'), $counts['draft'], 'heroicon-o-pencil-square', 'warning'),
            $this->stat(PublishVisibilityStateEnum::scheduled, __('capell-admin::table.page_status_scheduled'), $counts['scheduled'], 'heroicon-o-calendar', 'info'),
            $this->stat(PublishVisibilityStateEnum::published, __('capell-admin::table.page_status_published'), $counts['published'], 'heroicon-o-globe-alt', 'success'),
        ];
    }

    private function stat(PublishVisibilityStateEnum $state, string $label, int $count, string $icon, string $color): Stat
    {
        $url = $this->pageResource()::getUrl('index') . '?' . http_build_query([
            'tableFilters' => ['publish_status' => ['value' => $state->value]],
        ]);

        return Stat::make($label, number_format($count))
            ->icon($icon)
            ->color($count > 0 ? $color : 'gray')
            ->url($url);
    }

    /** @return class-string<PageResource> */
    private function pageResource(): string
    {
        if (is_string($this->resource) && is_a($this->resource, PageResource::class, true)) {
            return $this->resource;
        }

        /** @var class-string<PageResource> */
        return AdminSurfaceLookup::resource(ResourceEnum::Page);
    }

    /**
     * Counts for the actor's accessible sites, cached briefly per site scope.
     *
     * @return array{draft: int, scheduled: int, published: int}
     */
    private function counts(): array
    {
        $resource = $this->pageResource();
        $query = SiteAccess::current()->query(Page::class)->whereHas(
            'blueprint',
            static function (BuilderContract $query) use ($resource): void {
                $resource::applyTypeAdminResourceConstraint($query);
            },
        );
        $key = 'capell-admin:page-status-stats:' . hash('sha256', $query->toRawSql());

        /** @var array{draft: int, scheduled: int, published: int} */
        return Cache::remember($key, self::CACHE_SECONDS, static fn (): array => [
            'draft' => (clone $query)->draft()->count(),
            'scheduled' => (clone $query)->scheduled()->count(),
            'published' => (clone $query)->published()->count(),
        ]);
    }
}
