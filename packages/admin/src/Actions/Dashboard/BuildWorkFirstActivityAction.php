<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Dashboard;

use Capell\Admin\Actions\Pages\ResolvePageEditorProviderAction;
use Capell\Admin\Contracts\Dashboard\DashboardActivityContributor;
use Capell\Admin\Contracts\DashboardReports\ActivityTrailQueryProvider;
use Capell\Admin\Data\Dashboard\DashboardActivityItemData;
use Capell\Admin\Support\Activity\ActivityPageAccess;
use Capell\Admin\Support\Dashboard\DashboardSiteEvaluator;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Activitylog\Models\Activity;

final class BuildWorkFirstActivityAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<string>  $retainedKeys
     * @return list<DashboardActivityItemData>
     */
    public function handle(Authenticatable $actor, ?int $siteId, ?string $language, int $limit = 5, array $retainedKeys = []): array
    {
        $items = [];
        $evaluator = resolve(DashboardSiteEvaluator::class);
        foreach ($evaluator->siteIds($actor, $siteId) as $candidate) {
            $items = [...$items, ...$evaluator->run($actor, $candidate, fn (): array => $this->handleSite($actor, $candidate, $language, $limit, $retainedKeys))];
        }

        usort($items, static fn ($left, $right): int => CarbonImmutable::parse($right->occurredAt)->getTimestamp() <=> CarbonImmutable::parse($left->occurredAt)->getTimestamp());

        return array_values(array_filter($items, static fn (DashboardActivityItemData $item, int $index): bool => $index < max(0, $limit) || in_array($item->key, $retainedKeys, true), ARRAY_FILTER_USE_BOTH));
    }

    /** The half hour an activity key names, or null for a key of a contributor. */
    private function periodOf(string $key): ?int
    {
        return preg_match('/^activity-(\d+)-[0-9a-f]{64}$/', $key, $matches) === 1 ? (int) $matches[1] : null;
    }

    /**
     * @param  list<string>  $retainedKeys
     * @return list<DashboardActivityItemData>
     */
    private function handleSite(Authenticatable $actor, ?int $siteId, ?string $language, int $limit = 5, array $retainedKeys = []): array
    {
        if (! Gate::forUser($actor)->allows('viewAny', Activity::class)) {
            return [];
        }

        $query = resolve(ActivityPageAccess::class)->scope(SiteAccess::forActor($actor)->scope(resolve(ActivityTrailQueryProvider::class)->build()), $actor)
            ->whereNotNull('causer_id')
            ->whereIn('event', ['created', 'updated', 'deleted'])
            ->whereHasMorph('subject', [Page::class, Translation::class], function (Builder $query, string $type) use ($actor, $siteId, $language): void {
                if ($type === Translation::class) {
                    $query->whereHasMorph('translatable', [Page::class], fn (Builder $pages): Builder => $pages
                        ->when($siteId !== null, fn (Builder $pages): Builder => $pages->where('site_id', $siteId)));
                    if ($language !== null) {
                        $query->whereHas('language', fn (Builder $languages): Builder => $languages->where('code', $language));
                    }
                } else {
                    $query->when($siteId !== null, fn (Builder $pages): Builder => $pages->where('site_id', $siteId))
                        ->when($language !== null, fn (Builder $pages): Builder => resolve(ConstrainDashboardPageLanguageAction::class)->handle($pages, SiteAccess::forActor($actor), $language));
                }
            })
            ->with(['causer', 'subject' => function (Relation $subject): void {
                if ($subject instanceof MorphTo) {
                    $subject->morphWith([Page::class => ['site', 'blueprint'], Translation::class => ['translatable.site', 'translatable.blueprint']]);
                }
            }])
            ->latest('created_at')->latest('id');
        $items = [];
        $pages = [];
        $retainedPeriods = array_filter(array_map($this->periodOf(...), $retainedKeys), is_int(...));
        $readBackTo = $retainedPeriods === [] ? PHP_INT_MAX : min($retainedPeriods);
        $oldestPeriod = null;
        // A handful of rows fills the list, and each brings its page along.
        foreach ($query->lazy(50) as $activity) {
            if (! $activity instanceof Activity) {
                continue;
            }

            if (! Gate::forUser($actor)->allows('view', $activity)) {
                continue;
            }

            $properties = $activity->properties;
            $fields = array_keys((array) ($properties?->get('attributes', []) ?? []));
            if ($activity->event === 'updated' && array_diff($fields, ['updated_at', 'updated_by', 'created_at', 'created_by']) === []) {
                continue;
            }

            $subject = $activity->subject;
            $page = $subject instanceof Translation ? $subject->translatable : $subject;
            if (! $page instanceof Page) {
                continue;
            }

            if (! Gate::forUser($actor)->allows('view', $page)) {
                continue;
            }

            if ($activity->created_at === null) {
                continue;
            }

            $period = intdiv($activity->created_at->getTimestamp(), 1800);

            // Newest first: once enough is found, only changes in the same half hour can still add to it, and rows on
            // the screen are no older than the half hour in their key, whether they are still there or not.
            if ($period !== $oldestPeriod && $period < $readBackTo && count($items) >= max(0, $limit)) {
                break;
            }

            $oldestPeriod = $period;
            $page->loadMissing('site');
            $key = $page->getKey() . ':' . $activity->causer_type . ':' . $activity->causer_id . ':' . $activity->event . ':' . $period;
            $itemKey = 'activity-' . $period . '-' . hash('sha256', $key);
            if (isset($items[$key])) {
                $items[$key]->changes++;

                continue;
            }

            $pages[$itemKey] = $page;
            $items[$key] = new DashboardActivityItemData(
                key: $itemKey,
                siteId: (int) $page->site_id,
                siteName: $page->site->name,
                title: $page->name,
                actor: (string) ($activity->causer?->getAttribute('name') ?? __('capell-admin::work-first.former_teammate')),
                event: (string) $activity->event,
                occurredAt: CarbonImmutable::instance($activity->created_at)->toIso8601String(),
                url: Gate::forUser($actor)->allows('update', $page) ? '' : null, // Filled in below for the rows that are shown.
                pageId: (int) $page->getKey(),
            );
        }

        $items = array_values($items);
        foreach (app()->tagged(DashboardActivityContributor::TAG) as $contributor) {
            if ($contributor instanceof DashboardActivityContributor) {
                foreach ($contributor->build($actor, $siteId, $language, $limit, $retainedKeys) as $item) {
                    if ($item instanceof DashboardActivityItemData && resolve(CanViewDashboardItemAction::class)->handle($actor, $item->siteId, $siteId, $item->pageId, $language)) {
                        $items[] = $item;
                    }
                }
            }
        }

        usort($items, static fn (DashboardActivityItemData $left, DashboardActivityItemData $right): int => CarbonImmutable::parse($right->occurredAt)->getTimestamp() <=> CarbonImmutable::parse($left->occurredAt)->getTimestamp());

        $shown = array_values(array_filter($items, static fn (DashboardActivityItemData $item, int $index): bool => $index < max(0, $limit) || in_array($item->key, $retainedKeys, true), ARRAY_FILTER_USE_BOTH));

        return $this->openWhereEachPageIsEdited($shown, $pages);
    }

    /**
     * Only for the items shown, so the pages of a long history are not all read for their editor.
     *
     * @param  list<DashboardActivityItemData>  $items
     * @param  array<string, Page>  $pages
     * @return list<DashboardActivityItemData>
     */
    private function openWhereEachPageIsEdited(array $items, array $pages): array
    {
        $editors = resolve(ResolvePageEditorProviderAction::class);
        $editors->prepare(array_intersect_key($pages, array_flip(array_column($items, 'key'))));

        foreach ($items as $item) {
            if ($item->url !== null && isset($pages[$item->key])) {
                $item->url = $editors->handle($pages[$item->key])['url'];
            }
        }

        return $items;
    }
}
