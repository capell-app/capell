<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Data\Pages\PageRelationshipCountsData;
use Capell\Admin\Data\RecordDeletionImpactData;
use Capell\Admin\Data\RecordRelationshipCountData;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeKind;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

final class BuildPageDeletionImpactAction
{
    use AsFake;
    use AsObject;

    /**
     * Bound by the package that has the menus: a callable that takes the pages and returns how many different
     * menus link to them. Core keeps no list of its own.
     */
    public const string MENU_COUNTER = 'capell.admin.menus-linking-to-pages';

    /** How many pages the box names before it only counts the rest. */
    private const int NAMED_PAGES = 5;

    /** @param  Model&Pageable<covariant Model>  $page */
    public function handle(Model&Pageable $page): RecordDeletionImpactData
    {
        $counts = PageRelationshipCountsData::fromPage($page);
        $urls = $this->relationship($counts, 'urls');

        return $this->build(
            pagesUnder: $this->namesOfPagesUnder([$page]),
            urls: $urls->count,
            redirects: $this->redirectCount([$page]),
            menus: $this->menuCount([$page]),
            links: $this->incomingLinkCount([$page]),
            canBringBack: Gate::allows('restore', $page),
            referencesUrl: $urls->url,
        );
    }

    /** @param iterable<Model&Pageable<covariant Model>> $pages */
    public function handleMany(iterable $pages): RecordDeletionImpactData
    {
        $urls = 0;
        $selected = [];

        foreach ($pages as $page) {
            $counts = PageRelationshipCountsData::fromPage($page);
            $urls += $this->relationship($counts, 'urls')->count;
            $selected[] = $page;
        }

        return $this->build($this->namesOfPagesUnder($selected), $urls, $this->redirectCount($selected), $this->menuCount($selected), $this->incomingLinkCount($selected), canBringBack: $selected !== [] && array_all($selected, static fn (Model $page): bool => Gate::allows('restore', $page)), severalSelected: count($selected) > 1);
    }

    /**
     * @param  list<string>  $pagesUnder
     * @param  int  $urls  every address of the pages, redirects included
     */
    private function build(array $pagesUnder, int $urls, int $redirects, int $menus, int $links, bool $canBringBack, ?string $referencesUrl = null, bool $severalSelected = false): RecordDeletionImpactData
    {
        $addresses = max(0, $urls - $redirects);
        $parts = array_filter([
            $addresses > 0 ? trans_choice('capell-admin::generic.deletion_impact_page_urls', $addresses, ['count' => $addresses]) : null,
            $redirects > 0 ? trans_choice('capell-admin::generic.deletion_impact_redirects', $redirects, ['count' => $redirects]) : null,
            $menus > 0 ? trans_choice('capell-admin::generic.deletion_impact_menus', $menus, ['count' => $menus]) : null,
            $links > 0 ? trans_choice('capell-admin::generic.deletion_impact_incoming_links', $links, ['count' => $links]) : null,
        ]);

        return new RecordDeletionImpactData(
            // The pages that also go are named on their own line.
            knownReferenceCount: $urls + $menus + $links,
            // Links come from tracked content only, so a count is never the full picture.
            authoritative: false,
            noReferencesLabel: (string) __('capell-admin::generic.deletion_impact_no_tracked_uses'),
            affectedLabel: $parts === [] ? null : implode(', ', $parts),
            referencesUrl: $referencesUrl,
            reviewLabel: (string) __('capell-admin::generic.deletion_impact_links_review'),
            pagesLabel: $this->pagesLabel($pagesUnder, $severalSelected, $canBringBack),
        );
    }

    /** @param  list<string>  $names */
    private function pagesLabel(array $names, bool $severalSelected, bool $canBringBack): ?string
    {
        $count = count($names);

        if ($count === 0) {
            return null;
        }

        $named = implode(', ', array_slice($names, 0, self::NAMED_PAGES));

        if ($count > self::NAMED_PAGES) {
            $named = (string) __('capell-admin::page_deletion.names_and_more', [
                'names' => $named,
                'count' => $count - self::NAMED_PAGES,
            ]);
        }

        $label = $severalSelected
            ? trans_choice('capell-admin::page_deletion.also_deletes_selected', $count, ['names' => $named])
            : trans_choice('capell-admin::page_deletion.also_deletes', $count, ['names' => $named]);

        return $canBringBack
            ? $label . ' ' . trans_choice('capell-admin::page_deletion.bring_back', $count)
            : $label;
    }

    /**
     * Every page below the given ones, at any depth: deleting a page takes them all. A page
     * that was selected itself is not one of the others that go with it.
     *
     * @param  list<Model&Pageable<covariant Model>>  $pages
     * @return list<string>
     */
    private function namesOfPagesUnder(array $pages): array
    {
        $names = [];
        $selected = array_map(static fn (Model $page): int => (int) $page->getKey(), $pages);

        foreach ($pages as $page) {
            if (! $page instanceof Page) {
                continue;
            }

            if (! $page::hasPageHierarchy()) {
                continue;
            }

            $names += SiteAccess::current()
                // By key, so pages added since this one was loaded are named too.
                ->scope($page::query()->whereDescendantOf($page->getKey()))
                ->whereNotIn($page->getQualifiedKeyName(), $selected)
                ->orderBy($page->getLftName())
                ->pluck('name', $page->getKeyName())
                ->all();
        }

        return array_values(array_map(strval(...), $names));
    }

    /**
     * Old addresses that forward to the pages and stop doing so with them.
     *
     * @param  list<Model&Pageable<covariant Model>>  $pages
     */
    private function redirectCount(array $pages): int
    {
        return $pages === [] ? 0 : SiteAccess::current()->query(PageUrl::class)
            ->redirects()
            ->where('pageable_type', $pages[0]->getMorphClass())
            ->whereIn('pageable_id', array_map(static fn (Model $page): int => (int) $page->getKey(), $pages))
            ->count();
    }

    /** @param  list<Model&Pageable<covariant Model>>  $pages */
    private function menuCount(array $pages): int
    {
        if ($pages === [] || ! app()->bound(self::MENU_COUNTER)) {
            return 0;
        }

        try {
            $counter = resolve(self::MENU_COUNTER);
            $count = is_callable($counter) ? $counter($pages) : 0;
        } catch (Throwable $throwable) {
            // A package that cannot count its menus must not keep anybody from deleting a page.
            report($throwable);

            return 0;
        }

        return is_int($count) ? max(0, $count) : 0;
    }

    /**
     * Distinct pages and blocks that link to the selected pages, limited to sites the editor can use.
     *
     * @param  list<Model&Pageable<covariant Model>>  $pages
     */
    private function incomingLinkCount(array $pages): int
    {
        $ids = array_values(array_unique(array_map(static fn (Model $page): int => (int) $page->getKey(), $pages)));

        if ($ids === []) {
            return 0;
        }

        $edges = SiteAccess::current()->scope(
            ContentGraphEdge::query()
                ->where('target_type', $pages[0]::class)
                ->whereIn('target_id', $ids)
                ->whereIn('kind', [
                    ContentGraphEdgeKind::LinksToPage->value,
                    ContentGraphEdgeKind::RelatesToPage->value,
                    ContentGraphEdgeKind::ReferencedByProperty->value,
                    ContentGraphEdgeKind::RedirectsToUrl->value,
                ])
                // A page does not count as affected by itself or by another page in the same delete.
                ->where(fn (Builder $query): Builder => $query
                    ->where('source_type', '!=', $pages[0]::class)
                    ->orWhereNotIn('source_id', $ids)),
        )->get(['source_type', 'source_id']);

        return $edges->unique(static fn (ContentGraphEdge $edge): string => $edge->source_type . ':' . $edge->source_id)->count();
    }

    private function relationship(PageRelationshipCountsData $counts, string $key): RecordRelationshipCountData
    {
        foreach ($counts->counts() as $relationship) {
            if ($relationship->key === $key) {
                return $relationship;
            }
        }

        throw new LogicException(sprintf('Page %s relationship count is required.', $key));
    }
}
