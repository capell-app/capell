<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Pages;

use Capell\Admin\Data\RecordRelationshipCountData;
use Capell\Admin\Filament\Resources\PageUrls\PageUrlResource;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

final class PageRelationshipCountsData extends Data
{
    public function __construct(
        public readonly int $childrenCount,
        public readonly int $urlCount,
        public readonly ?string $pageUrlsUrl = null,
    ) {}

    /**
     * Blog articles and events are pages without being a Page model, and have no child pages.
     *
     * @param  Model&Pageable<covariant Model>  $page
     */
    public static function fromPage(Model&Pageable $page): self
    {
        $attributes = $page->getAttributes();
        $childrenCount = match (true) {
            ! $page::hasPageHierarchy() => 0,
            is_numeric($attributes['children_count'] ?? null) => (int) $attributes['children_count'],
            default => SiteAccess::current()->scope($page->children()->getQuery())->count(),
        };
        $urlCount = is_numeric($attributes['page_urls_count'] ?? null)
            ? (int) $attributes['page_urls_count']
            : ($page->relationLoaded('pageUrls') ? $page->pageUrls->count() : $page->pageUrls()->count());

        return new self(
            childrenCount: $childrenCount,
            urlCount: $urlCount,
            pageUrlsUrl: $urlCount > 0 ? PageUrlResource::getUrl('index', [
                'filters[pageable][pageable_type]' => $page->getMorphClass(),
                'filters[pageable][pageable_id]' => $page->getKey(),
            ]) : null,
        );
    }

    /** @return list<RecordRelationshipCountData> */
    public function counts(): array
    {
        return [
            new RecordRelationshipCountData(
                key: 'children',
                label: (string) __('capell-admin::table.page_relationship_children'),
                count: $this->childrenCount,
            ),
            new RecordRelationshipCountData(
                key: 'urls',
                label: (string) __('capell-admin::table.page_relationship_urls'),
                count: $this->urlCount,
                url: $this->pageUrlsUrl,
            ),
        ];
    }
}
