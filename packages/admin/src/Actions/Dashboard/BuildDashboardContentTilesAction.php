<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Data\Dashboard\DashboardContentCountData;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * The tiles of the dashboard's content status row: published, drafts and pages in review, then
 * whatever installed features contribute. A tile exists only when its feature is installed and the
 * actor may see what it counts, and links to the list it counts.
 */
final class BuildDashboardContentTilesAction
{
    use AsFake;
    use AsObject;

    /** @return list<DashboardContentCountData> */
    public function handle(Authenticatable $actor, ?int $siteId, ?string $language): array
    {
        $tiles = [];

        if (PageResource::canViewAny()) {
            $tiles[] = $this->pageTile('published', (string) __('capell-admin::dashboard.work_first_status_published'), PublishVisibilityStateEnum::published, $siteId, 10);
            $tiles[] = $this->pageTile('drafts', (string) __('capell-admin::dashboard.content_tile_drafts'), PublishVisibilityStateEnum::draft, $siteId, 20);
        }

        $review = resolve(DashboardApprovalsDataProvider::class)->build($actor, $siteId, 0, $language);
        if ($review->available && $review->canReview) {
            $tiles[] = new DashboardContentCountData('in-review', (string) __('capell-admin::dashboard.content_tile_in_review'), $review->teamReviewCount, $review->teamReviewUrl, 30);
        }

        foreach (app()->tagged(DashboardContentCountContributor::TAG) as $contributor) {
            if (! $contributor instanceof DashboardContentCountContributor) {
                continue;
            }

            try {
                foreach ($contributor->counts($actor, $siteId) as $tile) {
                    if ($tile instanceof DashboardContentCountData && ! array_any($tiles, static fn (DashboardContentCountData $existing): bool => $existing->key === $tile->key)) {
                        $tiles[] = $tile;
                    }
                }
            } catch (Throwable $throwable) {
                report($throwable);
                Log::warning('A dashboard content count contributor failed and was skipped.', ['contributor' => $contributor::class]);
            }
        }

        usort($tiles, static fn (DashboardContentCountData $left, DashboardContentCountData $right): int => [$left->sort, $left->key] <=> [$right->sort, $right->key]);

        return $tiles;
    }

    /**
     * Counts from the query the Pages list is built on, so the tile and the list it opens cannot
     * disagree, and in one SQL count however many pages there are.
     */
    private function pageTile(string $key, string $label, PublishVisibilityStateEnum $state, ?int $siteId, int $sort): DashboardContentCountData
    {
        /** @var Builder<Page> $pages */
        $pages = PageResource::listKitQuery();
        $pages->when($siteId !== null, static fn (Builder $query): Builder => $query->where($query->qualifyColumn('site_id'), $siteId));

        $count = $state === PublishVisibilityStateEnum::draft ? $pages->draft()->count() : $pages->published()->count();

        $filters = ['publish_status' => ['value' => $state->value]];
        if ($siteId !== null) {
            $filters['site_id'] = ['value' => $siteId];
        }

        return new DashboardContentCountData($key, $label, $count, PageResource::getUrl('index', ['filters' => $filters]), $sort);
    }
}
