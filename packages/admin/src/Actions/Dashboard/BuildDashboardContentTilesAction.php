<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Contracts\Dashboard\DashboardApprovalsDataProvider;
use Capell\Admin\Contracts\Dashboard\DashboardContentCountContributor;
use Capell\Admin\Data\Dashboard\DashboardContentCountData;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Page;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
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

        // Site-scoped roles are read one site at a time, as the other dashboard panels do, so a role held
        // on one site never counts pages of another.
        $evaluator = resolve(DashboardSiteEvaluator::class);
        $counts = ['published' => 0, 'drafts' => 0];
        $viewable = false;
        foreach ($evaluator->siteIds($actor, $siteId) as $candidate) {
            $siteCounts = $evaluator->run($actor, $candidate, fn (): ?array => Gate::forUser($actor)->allows('viewAny', Page::class) ? $this->pageCounts($candidate) : null);
            if ($siteCounts !== null) {
                $viewable = true;
                $counts['published'] += $siteCounts['published'];
                $counts['drafts'] += $siteCounts['drafts'];
            }
        }

        if ($viewable) {
            $tiles[] = $this->pageTile('published', (string) __('capell-admin::dashboard.work_first_status_published'), $counts['published'], PublishVisibilityStateEnum::published, $siteId, 10);
            $tiles[] = $this->pageTile('drafts', (string) __('capell-admin::dashboard.content_tile_drafts'), $counts['drafts'], PublishVisibilityStateEnum::draft, $siteId, 20);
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
     * Counts from the query the Pages list is built on, so a tile and the list it opens cannot
     * disagree, in one SQL count per state however many pages there are.
     *
     * @return array{published: int, drafts: int}
     */
    private function pageCounts(int $siteId): array
    {
        /** @var Builder<Page> $published */
        $published = PageResource::listKitQuery();
        /** @var Builder<Page> $drafts */
        $drafts = PageResource::listKitQuery();

        return [
            'published' => $published->where($published->qualifyColumn('site_id'), $siteId)->published()->count(),
            'drafts' => $drafts->where($drafts->qualifyColumn('site_id'), $siteId)->draft()->count(),
        ];
    }

    private function pageTile(string $key, string $label, int $count, PublishVisibilityStateEnum $state, ?int $siteId, int $sort): DashboardContentCountData
    {
        $filters = ['publish_status' => ['value' => $state->value]];
        if ($siteId !== null) {
            $filters['site_id'] = ['value' => $siteId];
        }

        return new DashboardContentCountData($key, $label, $count, PageResource::getUrl('index', ['filters' => $filters]), $sort);
    }
}
