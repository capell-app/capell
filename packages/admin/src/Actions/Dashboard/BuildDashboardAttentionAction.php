<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Actions\Publishing\BuildPublishReadinessAction;
use Capell\Admin\Data\Reports\ReportFindingData;
use Capell\Admin\Enums\Reports\ReportFindingSeverity;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\Reports\ReportFindingStore;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildDashboardAttentionAction
{
    use AsFake;
    use AsObject;

    private const int Limit = 3;

    /** A store older than this is ignored and the tile checks the pages itself. */
    private const int UseStoreForHours = 6;

    /** @return list<ReportFindingData> */
    public function handle(Authenticatable $actor, ?int $siteId = null): array
    {
        if (! PageResource::canViewAny()) {
            return [];
        }

        // While the scheduled refresh keeps the shared store fresh the tile reads it; if it is empty or has gone stale
        // (no scheduler running) the tile checks the pages itself, as it always did.
        if ($this->refreshedAt($actor, $siteId) instanceof CarbonImmutable) {
            return resolve(ReportFindingStore::class)->needingAttention($this->siteIds($actor, $siteId), self::Limit);
        }

        return $this->livePageSetup($actor, $siteId);
    }

    /** When the oldest slice behind the tile was refreshed, or null when the tile is not reading the store. */
    public function refreshedAt(Authenticatable $actor, ?int $siteId = null): ?CarbonImmutable
    {
        $siteIds = $this->siteIds($actor, $siteId);
        $refreshedAt = $siteIds === [] ? null : resolve(ReportFindingStore::class)->oldestRefresh($siteIds);

        return $refreshedAt instanceof CarbonImmutable && $refreshedAt->gte(now()->subHours(self::UseStoreForHours))
            ? $refreshedAt
            : null;
    }

    /** @return list<int> */
    private function siteIds(Authenticatable $actor, ?int $siteId): array
    {
        $ids = SiteAccess::forActor($actor)->query(Site::class)
            ->when($siteId !== null, fn (Builder $query): Builder => $query->whereKey($siteId))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values($ids);
    }

    /** @return list<ReportFindingData> */
    private function livePageSetup(Authenticatable $actor, ?int $siteId): array
    {
        return array_values(SiteAccess::forActor($actor)->query(Page::class)
            ->when($siteId !== null, fn (Builder $query): Builder => $query->where('site_id', $siteId))
            ->where(fn (Builder $query): Builder => $query->whereDoesntHave('blueprint')
                ->orWhereDoesntHave('layout')->orWhereDoesntHave('translations')
                ->orWhereDoesntHave('pageUrls', fn (Builder $urls): Builder => $urls->enabled()))
            ->orderByRaw('CASE WHEN blueprint_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('id')
            ->limit(self::Limit)
            ->get(['id', 'name', 'site_id', 'blueprint_id', 'layout_id', 'visible_from', 'visible_until', 'deleted_at'])
            ->map(fn (Page $page): ReportFindingData => $this->finding($page))
            ->all());
    }

    private function finding(Page $page): ReportFindingData
    {
        $missingBlueprint = $page->getAttribute('blueprint_id') === null;
        $readiness = BuildPublishReadinessAction::run($page);

        return new ReportFindingData(
            severity: ReportFindingSeverity::Critical,
            title: (string) __('capell-admin::dashboard.attention_page_setup'),
            description: (string) __('capell-admin::dashboard.attention_blocked_description', ['count' => count($readiness->blockingCheckIds)]),
            recordLabel: $page->name,
            actionLabel: (string) __('capell-admin::dashboard.review_content'),
            url: ! $missingBlueprint && PageResource::canEdit($page)
                    ? GetEditPageResourceUrlAction::run($page)
                    : PageResource::getUrl(),
            id: 'page-setup-' . $page->getKey(),
        );
    }
}
