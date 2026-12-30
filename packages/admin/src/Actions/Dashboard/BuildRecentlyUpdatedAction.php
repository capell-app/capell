<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Data\Dashboard\DashboardRecentlyUpdatedData;
use Capell\Admin\Data\Dashboard\DashboardRecentlyUpdatedItemData;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\EventSourcing\Enums\PageVersionSource;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Gate;

final class BuildRecentlyUpdatedAction
{
    public function handle(Authenticatable $actor, ?int $siteId, ?string $language, int $limit): DashboardRecentlyUpdatedData
    {
        $items = [];
        $total = 0;
        $evaluator = resolve(DashboardSiteEvaluator::class);
        foreach ($evaluator->siteIds($actor, $siteId) as $candidate) {
            $result = $evaluator->run($actor, $candidate, fn (): DashboardRecentlyUpdatedData => $this->handleSite($actor, $candidate, $language, $limit));
            $total += $result->total;
            $items = [...$items, ...$result->items];
        }

        usort($items, static fn ($left, $right): int => ($right->updatedAt ?? '') <=> ($left->updatedAt ?? ''));

        return new DashboardRecentlyUpdatedData($total, array_slice($items, 0, max(0, $limit)));
    }

    private function handleSite(Authenticatable $actor, ?int $siteId, ?string $language, int $limit): DashboardRecentlyUpdatedData
    {
        if ($limit < 1 || ! Gate::forUser($actor)->allows('viewAny', Page::class)) {
            return new DashboardRecentlyUpdatedData(0, []);
        }

        $pages = SiteAccess::forActor($actor)->query(Page::class)
            ->with(['site', 'editor'])
            ->when($siteId !== null, fn (Builder $query): Builder => $query->where('site_id', $siteId))
            ->when($language !== null, fn (Builder $query): Builder => resolve(ConstrainDashboardPageLanguageAction::class)->handle($query, SiteAccess::forActor($actor), $language))
            ->latest('updated_at')->latest('id')->lazy();
        $listed = [];
        $items = [];
        $total = 0;
        foreach ($pages as $page) {
            if (! Gate::forUser($actor)->allows('view', $page)) {
                continue;
            }

            if ($page->site === null) {
                continue;
            }

            $total++;
            if (count($listed) >= $limit) {
                continue;
            }

            $listed[] = $page;
        }

        $sources = $this->latestVersionSources($actor, array_values(array_filter(
            array_map(static fn (Page $page): ?string => data_get($page->editor, 'name') === null ? $page->uuid : null, $listed),
        )));

        EloquentCollection::make($listed)->loadMissing('blueprint');

        foreach ($listed as $page) {
            $items[] = new DashboardRecentlyUpdatedItemData(
                title: $page->name,
                siteName: $page->site->name,
                editor: (string) (data_get($page->editor, 'name', $this->unattributedEditor($sources[$page->uuid] ?? null))),
                updatedAt: $page->updated_at?->toIso8601String(),
                editUrl: Gate::forUser($actor)->allows('update', $page) && $page->blueprint_id !== null ? GetEditPageResourceUrlAction::run($page) : null,
            );
        }

        return new DashboardRecentlyUpdatedData($total, $items);
    }

    /**
     * Where each page's latest version came from, for pages no person saved, in one query.
     *
     * @param  list<string>  $uuids
     * @return array<string, PageVersionSource>
     */
    private function latestVersionSources(Authenticatable $actor, array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }

        $table = (new PageRevision)->getTable();
        $sources = [];

        $revisions = SiteAccess::forActor($actor)->query(PageRevision::class)
            ->whereIn($table . '.page_uuid', $uuids)
            // Only each page's latest version.
            ->where($table . '.version', fn (QueryBuilder $latest): QueryBuilder => $latest
                ->from($table, 'latest_revision')
                ->selectRaw('max(latest_revision.version)')
                ->whereColumn('latest_revision.page_uuid', $table . '.page_uuid'))
            ->get([$table . '.page_uuid', $table . '.source', $table . '.is_rollback']);

        foreach ($revisions as $revision) {
            $sources[$revision->page_uuid] = $revision->versionSource();
        }

        return $sources;
    }

    /** Names a change no person made the way the page's version history does, rather than "Unknown editor". */
    private function unattributedEditor(?PageVersionSource $source): string
    {
        return (string) match ($source) {
            PageVersionSource::Import => __('capell-admin::event-sourcing.import_actor'),
            PageVersionSource::Publish => __('capell-admin::event-sourcing.publish_actor'),
            default => __('capell-admin::event-sourcing.system_actor'),
        };
    }
}
