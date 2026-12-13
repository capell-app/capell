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

        if (Gate::forUser($actor)->allows('viewAny', Page::class)) {
            $counts = resolve(BuildContentStatusAction::class)->handle($actor, $siteId, $language);
            $tiles[] = $this->pageTile('published', (string) __('capell-admin::dashboard.work_first_status_published'), $counts['published'] ?? 0, PublishVisibilityStateEnum::published, 10);
            $tiles[] = $this->pageTile('drafts', (string) __('capell-admin::dashboard.content_tile_drafts'), $counts['draft'] ?? 0, PublishVisibilityStateEnum::draft, 20);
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

    private function pageTile(string $key, string $label, int $count, PublishVisibilityStateEnum $state, int $sort): DashboardContentCountData
    {
        $url = PageResource::canViewAny()
            ? PageResource::getUrl('index', ['filters' => ['publish_status' => ['value' => $state->value]]])
            : null;

        return new DashboardContentCountData($key, $label, $count, $url, $sort);
    }
}
