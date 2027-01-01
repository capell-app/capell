<?php

declare(strict_types=1);

namespace Capell\Core\Support\Url;

use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Translation;
use Capell\Core\Support\PageTree\PageFamily;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Finds another address for each page in the bin whose own one belongs to somebody else now. The other page keeps its
 * address. What stands beneath a page that moves, moves with it.
 *
 * @internal
 */
final class FreeAddressesForRestore
{
    /** @var array<string, string> the old address => the new one, for the pages that lost their own */
    public private(set) array $moved = [];

    /** @var list<string> old addresses that led to a page and now belong to another one */
    public private(set) array $lost = [];

    /** @var array<int, string> the new address of a stored one, by its key */
    private array $addresses = [];

    /** @var list<int> */
    private array $redirectsToDrop = [];

    /** @var list<array{page: int, language: int, slug: string}> */
    private array $slugs = [];

    /** @param  list<int>  $ids  the pages that come back together */
    private function __construct(private readonly Page $page, private readonly array $ids)
    {
        $this->work();
    }

    /** @param  list<int>  $ids  the pages that come back together */
    public static function plan(Page $page, array $ids): self
    {
        return new self($page, $ids);
    }

    public function isNeeded(): bool
    {
        return $this->moved !== [] || $this->lost !== [];
    }

    /** The new address of one of these pages, or null when it keeps its own. */
    public function newAddressOf(Page $page): ?string
    {
        $key = PageUrl::query()->withTrashed()
            ->where('pageable_type', $page->getMorphClass())
            ->where('pageable_id', $page->getKey())
            ->whereKey(array_keys($this->addresses))
            ->orderBy('id')
            ->value('id');

        return is_numeric($key) ? $this->addresses[(int) $key] : null;
    }

    /** Stores the plan on the records in the bin. Call it in the transaction that brings them back. */
    public function apply(): void
    {
        PageUrl::onlyTrashed()->whereKey($this->redirectsToDrop)->toBase()->delete();

        foreach ($this->addresses as $key => $address) {
            PageUrl::onlyTrashed()->whereKey($key)->toBase()->update(['url' => $address]);
        }

        foreach ($this->slugs as ['page' => $page, 'language' => $language, 'slug' => $slug]) {
            $translations = Translation::withTrashed()
                ->where('translatable_type', $this->page->getMorphClass())
                ->where('translatable_id', $page)
                ->where('language_id', $language)
                ->get();

            foreach ($translations as $translation) {
                $translation->meta = [...($translation->meta ?? []), 'slug' => $slug];
                $translation->saveQuietly();
            }
        }
    }

    private function work(): void
    {
        $stored = PageUrl::onlyTrashed()
            ->where('pageable_type', $this->page->getMorphClass())
            ->whereIn('pageable_id', [...$this->ids, ...PageFamily::descendantIds($this->page)])
            ->get();
        $coming = RepeatedPageUrls::leaveOut($stored->whereIn('pageable_id', $this->ids)->values())
            ->filter(static fn (PageUrl $url): bool => $url->status);
        // From the top, so what stands beneath a page is looked at with its new address.
        $order = array_flip($this->page->newQueryWithoutScopes()->whereKey($this->ids)->orderBy($this->page->getLftName())->toBase()->pluck('id')->all());

        foreach ($coming->sortBy(static fn (PageUrl $url): int => $order[$url->pageable_id] ?? PHP_INT_MAX) as $url) {
            $address = $this->addresses[(int) $url->getKey()] ?? (string) $url->url;

            if (! $this->isTaken($url, $address, $coming)) {
                continue;
            }

            if ($url->type !== null) {
                $this->redirectsToDrop[] = (int) $url->getKey();
                $this->lost[] = $address;

                continue;
            }

            $this->move($url, $address, $stored, $coming);
        }
    }

    /**
     * @param  Collection<int, PageUrl>  $stored
     * @param  Collection<int, PageUrl>  $coming
     */
    private function move(PageUrl $url, string $address, Collection $stored, Collection $coming): void
    {
        $above = Str::beforeLast($address, '/') . '/';
        // A home page has no word of its own.
        $word = Str::afterLast($address, '/') ?: 'page';
        $number = 2;

        if (preg_match('/^(.+)-(\d{1,9})$/', $word, $parts) === 1) {
            [$word, $number] = [$parts[1], (int) $parts[2] + 1];
        }

        while ($this->isTaken($url, $above . $word . '-' . $number, $coming) || $this->isKeptInTheBin($url, $above . $word . '-' . $number)) {
            $number++;
        }

        $slug = $word . '-' . $number;
        $this->moved[$address] = $above . $slug;
        $this->addresses[(int) $url->getKey()] = $above . $slug;
        $this->slugs[] = ['page' => (int) $url->pageable_id, 'language' => (int) $url->language_id, 'slug' => $slug];

        if ($address === '/') {
            return;
        }

        foreach ($stored as $beneath) {
            $current = $this->addresses[(int) $beneath->getKey()] ?? (string) $beneath->url;

            if ($beneath->type === null && $beneath->site_id === $url->site_id && $beneath->language_id === $url->language_id && str_starts_with($current, $address . '/')) {
                $this->addresses[(int) $beneath->getKey()] = $above . $slug . substr($current, strlen($address));
            }
        }
    }

    /** One in the bin keeps its address for its own return, and the table refuses the same one deleted in the same second. */
    private function isKeptInTheBin(PageUrl $url, string $address): bool
    {
        return PageUrl::onlyTrashed()
            ->where('site_id', $url->site_id)
            ->where('language_id', $url->language_id)
            ->where('url', $address)
            ->whereKeyNot($url->getKey())
            ->exists();
    }

    /** @param  Collection<int, PageUrl>  $coming */
    private function isTaken(PageUrl $url, string $address, Collection $coming): bool
    {
        if (PageUrl::query()
            ->where('site_id', $url->site_id)
            ->where('language_id', $url->language_id)
            ->where('url', $address)
            ->where('status', true)
            ->exists()) {
            return true;
        }

        return $coming->contains(fn (PageUrl $other): bool => ! $other->is($url)
            && $other->site_id === $url->site_id
            && $other->language_id === $url->language_id
            && ! in_array((int) $other->getKey(), $this->redirectsToDrop, true)
            && ($this->addresses[(int) $other->getKey()] ?? $other->url) === $address);
    }
}
