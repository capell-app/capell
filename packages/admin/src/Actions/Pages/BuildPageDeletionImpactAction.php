<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Data\Pages\PageRelationshipCountsData;
use Capell\Admin\Data\RecordDeletionImpactData;
use Capell\Admin\Data\RecordRelationshipCountData;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\ContentGraph\ContentGraphEdgeKind;
use Capell\Core\Models\ContentGraphEdge;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildPageDeletionImpactAction
{
    use AsFake;
    use AsObject;

    /** @param  Model&Pageable<covariant Model>  $page */
    public function handle(Model&Pageable $page): RecordDeletionImpactData
    {
        $counts = PageRelationshipCountsData::fromPage($page);
        $urls = $this->relationship($counts, 'urls');

        return $this->build(
            children: $this->relationship($counts, 'children')->count,
            urls: $urls->count,
            links: $this->incomingLinkCount([$page]),
            referencesUrl: $urls->url,
        );
    }

    /** @param iterable<Model&Pageable<covariant Model>> $pages */
    public function handleMany(iterable $pages): RecordDeletionImpactData
    {
        $children = 0;
        $urls = 0;
        $selected = [];

        foreach ($pages as $page) {
            $counts = PageRelationshipCountsData::fromPage($page);
            $children += $this->relationship($counts, 'children')->count;
            $urls += $this->relationship($counts, 'urls')->count;
            $selected[] = $page;
        }

        return $this->build($children, $urls, $this->incomingLinkCount($selected));
    }

    private function build(int $children, int $urls, int $links, ?string $referencesUrl = null): RecordDeletionImpactData
    {
        $parts = array_filter([
            $children > 0 ? trans_choice('capell-admin::generic.deletion_impact_child_pages', $children, ['count' => $children]) : null,
            $urls > 0 ? trans_choice('capell-admin::generic.deletion_impact_page_urls', $urls, ['count' => $urls]) : null,
            $links > 0 ? trans_choice('capell-admin::generic.deletion_impact_incoming_links', $links, ['count' => $links]) : null,
        ]);
        $total = $children + $urls + $links;

        return new RecordDeletionImpactData(
            knownReferenceCount: $total,
            // Links come from tracked content only, so a count is never the full picture.
            authoritative: false,
            noReferencesLabel: (string) __('capell-admin::generic.deletion_impact_no_tracked_uses'),
            affectedLabel: $parts === [] ? null : implode(', ', $parts),
            referencesUrl: $referencesUrl,
            reviewLabel: (string) __('capell-admin::generic.deletion_impact_links_review'),
        );
    }

    /**
     * Distinct pages, menus and content that link to the selected pages, limited to sites the editor can use.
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
                ->where('target_type', $pages[0]->getMorphClass())
                ->whereIn('target_id', $ids)
                ->whereIn('kind', [
                    ContentGraphEdgeKind::LinksToPage->value,
                    ContentGraphEdgeKind::RelatesToPage->value,
                    ContentGraphEdgeKind::ReferencedByProperty->value,
                    ContentGraphEdgeKind::RedirectsToUrl->value,
                ])
                // A page does not count as affected by itself or by another page in the same delete.
                ->where(fn (Builder $query): Builder => $query
                    ->where('source_type', '!=', $pages[0]->getMorphClass())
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
