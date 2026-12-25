<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Loader;

use Capell\Core\Actions\PublicRead\PageUrlIsPubliclyReadableAction;
use Capell\Core\Actions\Translations\ResolveLanguageFallbackChainAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Data\PublicRead\PublicReadStampData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Cache\PublicReadRequestMemo;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\Core\Support\PublicRead\PublicReadEligibilityState;
use Capell\Frontend\Contracts\FrontendContextReader;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Which pages a list on a public page may name: those a visitor can open, and
 * that do not stay out of lists.
 *
 * A list is made once and stored for everybody, so it holds what everybody
 * may open. A list on a page that is itself closed follows the same access
 * check as the page: it is made for the visitor who is asking, and not stored.
 *
 * Asked before a page's title, picture or count is read, with one query for
 * each two hundred pages.
 */
final class ListedPages
{
    private const int BATCH = 200;

    public function __construct(
        private readonly PublicPageReadEligibilityRegistry $eligibility,
        private readonly PublicReadEligibilityState $state,
        private readonly PublicReadRequestMemo $memo,
    ) {}

    /**
     * What a stored list depends on besides its pages, or null when it may not be stored.
     */
    public function cacheVariant(?int $siteId): ?string
    {
        if (! $this->eligibility->hasContributors()) {
            return '';
        }

        if ($this->areMadeForVisitor()) {
            return null;
        }

        $stamp = $this->state->stamp($siteId);

        return $stamp instanceof PublicReadStampData ? 'readable-' . $stamp->key() . ($this->isShownOnClosedPage() ? '-closed' : '') : null;
    }

    /**
     * Whether the lists on this page are made for the visitor who is asking, so that nothing that holds one may be stored.
     */
    public function areMadeForVisitor(): bool
    {
        return $this->eligibility->answersForVisitors() && $this->isShownOnClosedPage();
    }

    /**
     * @param  class-string<Model&Pageable<Model>>  $model
     * @param  list<int>  $ids  in the order of the list
     * @param  int|null  $limit  stop once this many are found
     * @return list<int>
     */
    public function among(string $model, array $ids, Language $language, ?int $limit = null): array
    {
        if ($ids === [] || ! $this->eligibility->filtersLists((new $model)->getMorphClass())) {
            return $limit === null ? $ids : array_slice($ids, 0, $limit);
        }

        $listed = [];

        foreach (array_chunk($ids, self::BATCH) as $batch) {
            array_push($listed, ...$this->listedIn($model, $batch, $language));

            if ($limit !== null && count($listed) >= $limit) {
                return array_slice($listed, 0, $limit);
            }
        }

        return $listed;
    }

    /**
     * The same rule for what a card shows of other pages: its parent, its children and how many there are.
     *
     * @param  Collection<int, Model&Pageable<Model>>  $pages
     */
    public function amongRelatives(Collection $pages, Language $language, bool $parents, bool $children, bool $childrenCount): void
    {
        if ($pages->isEmpty() || ! $this->eligibility->filtersLists((new Page)->getMorphClass())) {
            return;
        }

        if ($parents) {
            $listed = $this->keysAmong($pages->map(static fn (Model $page): mixed => $page->getAttribute('parent_id'))->filter()->all(), $language);

            $pages->each(static function (Model $page) use ($listed): void {
                if ($page->getAttribute('parent_id') !== null && ! isset($listed[(int) $page->getAttribute('parent_id')])) {
                    $page->setRelation('parent', null);
                    $page->setRelation('ancestors', new Collection);
                }
            });
        }

        if ($children) {
            $listed = $this->keysAmong($pages->flatMap(static fn (Model $page): array => $page->getRelation('children')->modelKeys())->all(), $language);

            $pages->each(static fn (Model $page): Model => $page->setRelation('children', $page->getRelation('children')->filter(
                static fn (Model $child): bool => isset($listed[(int) $child->getKey()]),
            )->values()));
        }

        if ($childrenCount) {
            $parentOf = Page::query()
                ->whereIn('parent_id', $pages->modelKeys())
                ->whereIn('site_id', $pages->pluck('site_id')->unique()->all())
                ->publishedDate()
                ->pluck('parent_id', 'id');
            $counts = array_count_values(array_map(
                static fn (int $id): int => (int) $parentOf[$id],
                $this->among(Page::class, array_values(array_map(intval(...), $parentOf->keys()->all())), $language),
            ));

            $pages->each(static fn (Model $page): Model => $page->setAttribute('children_count', $counts[(int) $page->getKey()] ?? 0));
        }
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return array<int, int>
     */
    private function keysAmong(array $ids, Language $language): array
    {
        return array_flip($this->among(Page::class, array_values(array_unique(array_map(intval(...), $ids))), $language));
    }

    /**
     * @param  class-string<Model&Pageable<Model>>  $model
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function listedIn(string $model, array $ids, Language $language): array
    {
        $languageIds = ResolveLanguageFallbackChainAction::run($language);
        $type = (new $model)->getMorphClass();
        $addresses = PageUrl::query()
            ->with('siteDomain')
            ->where('pageable_type', $type)
            ->whereIn('pageable_id', $ids)
            ->whereNull('type')
            ->enabled()
            ->orderBy('id')
            ->get()
            // The address a card links to: the language's own, else the first it falls back to.
            ->sortBy(static function (PageUrl $address) use ($languageIds): int {
                $position = array_search((int) $address->language_id, $languageIds, true);

                return $position === false ? count($languageIds) : $position;
            })
            ->unique('pageable_id')
            ->keyBy('pageable_id');

        $candidates = array_map(static function (int $id) use ($addresses, $type): PublicPageReadCandidateData {
            $address = $addresses->get($id);

            try {
                $url = $address?->fullUrl() ?? '';
            } catch (Throwable) {
                $url = '';
            }

            return new PublicPageReadCandidateData(
                url: $url,
                siteId: $address?->site_id,
                languageId: $address?->language_id,
                pageableType: $type,
                pageableId: $id,
            );
        }, $ids);

        $decisions = $this->isShownOnClosedPage()
            ? $this->eligibility->allowsManyFor(request(), $candidates)
            : $this->eligibility->allowsMany($candidates);

        return array_values(array_filter($ids, static fn (int $position): bool => $decisions[$position], ARRAY_FILTER_USE_KEY));
    }

    private function isShownOnClosedPage(): bool
    {
        if (! $this->eligibility->hasContributors() || ! app()->bound(FrontendContextReader::class)) {
            return false;
        }

        $page = resolve(FrontendContextReader::class)->page();

        if (! $page instanceof Model || ! $page instanceof Pageable) {
            return false;
        }

        return $this->memo->remember(
            sprintf('page-closed:%s:%s', $page->getMorphClass(), (string) $page->getKey()),
            static function () use ($page): bool {
                $address = $page->relationLoaded('pageUrl') ? $page->getRelation('pageUrl') : null;

                // Without an address nobody can say that it is closed, so the list is the one for strangers.
                return $address instanceof PageUrl && ! PageUrlIsPubliclyReadableAction::run($address);
            },
        );
    }
}
