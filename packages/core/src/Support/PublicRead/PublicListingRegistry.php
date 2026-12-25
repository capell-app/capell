<?php

declare(strict_types=1);

namespace Capell\Core\Support\PublicRead;

use Capell\Core\Contracts\PublicRead\KeepsRecordsOutOfLists;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Registries\AbstractKeyedRegistry;
use Throwable;

/**
 * Collects the record types that can be open and stay out of lists.
 *
 * Lists do not ask this registry themselves. They ask
 * PublicPageReadEligibilityRegistry::allowsMany(), or
 * PageUrlsArePubliclyReadableAction, which ask it for them.
 *
 * A type whose answer cannot be read is left out of the list.
 *
 * @experimental
 *
 * @extends AbstractKeyedRegistry<KeepsRecordsOutOfLists>
 */
final class PublicListingRegistry extends AbstractKeyedRegistry
{
    private const int ADDRESSES_PER_QUERY = 500;

    public function register(KeepsRecordsOutOfLists $records): self
    {
        $this->setItem($records->pageableType(), $records);

        return $this;
    }

    public function hasContributors(): bool
    {
        return $this->allItems() !== [];
    }

    /**
     * @param  list<PublicPageReadCandidateData>  $candidates
     * @return list<bool> one decision per candidate, in order
     */
    public function mayBeListed(array $candidates): array
    {
        $candidates = array_values($candidates);

        if ($candidates === [] || ! $this->hasContributors()) {
            return array_fill(0, count($candidates), true);
        }

        try {
            $records = $this->records($candidates);
        } catch (Throwable $throwable) {
            report($throwable);

            return array_fill(0, count($candidates), false);
        }

        $ids = [];

        foreach ($records as [$type, $id]) {
            $ids[$type][(string) $id] = $id;
        }

        $keptOut = [];

        foreach ($ids as $type => $asked) {
            $asked = array_values($asked);

            try {
                $answer = $this->getItem($type)?->keptOutOfLists($asked) ?? [];
            } catch (Throwable $throwable) {
                report($throwable);
                $answer = $asked;
            }

            foreach ($answer as $id) {
                $keptOut[$type . ':' . $id] = true;
            }
        }

        return array_map(
            static fn (int $position): bool => ! isset($records[$position]) || ! isset($keptOut[$records[$position][0] . ':' . $records[$position][1]]),
            array_keys($candidates),
        );
    }

    /**
     * The record behind each candidate whose type is registered here. Some
     * lists hold only addresses, so those are looked up together.
     *
     * @param  list<PublicPageReadCandidateData>  $candidates
     * @return array<int, array{string, int|string}>
     */
    private function records(array $candidates): array
    {
        $records = [];
        $positions = [];
        $paths = [];

        foreach ($candidates as $position => $candidate) {
            if ($candidate->pageableType !== null && $candidate->pageableId !== null) {
                if ($this->hasItem($candidate->pageableType)) {
                    $records[$position] = [$candidate->pageableType, $candidate->pageableId];
                }

                continue;
            }

            $address = $this->address($candidate->url, $candidate->publishedOn);

            if ($address === null) {
                continue;
            }

            $positions[$address][] = $position;

            // A domain may have a path of its own, which the stored address leaves out.
            $segments = explode('/', trim((string) parse_url($address, PHP_URL_PATH), '/'));

            while ($segments !== []) {
                $paths['/' . implode('/', $segments)] = true;
                array_shift($segments);
            }
        }

        foreach (array_chunk(array_map(strval(...), array_keys($paths)), self::ADDRESSES_PER_QUERY) as $chunk) {
            $pageUrls = PageUrl::query()
                ->with('siteDomain')
                ->whereIn('pageable_type', array_keys($this->allItems()))
                ->whereIn('url', $chunk)
                ->enabled()
                ->get();

            foreach ($pageUrls as $pageUrl) {
                try {
                    $address = $this->address($pageUrl->fullUrl());
                } catch (Throwable) {
                    // Without an active domain it is nobody's address, so no list holds it.
                    continue;
                }

                foreach ($positions[$address] ?? [] as $position) {
                    $records[$position] = [(string) $pageUrl->pageable_type, (int) $pageUrl->pageable_id];
                }
            }
        }

        return $records;
    }

    /** An address without what does not name another record: the scheme, a query, a fragment, a last slash. */
    private function address(string $url, ?string $publishedOn = null): ?string
    {
        $url = trim($url);

        if (parse_url($url, PHP_URL_HOST) === null && $publishedOn !== null) {
            $url = rtrim($publishedOn, '/') . '/' . ltrim($url, '/');
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'])) {
            return null;
        }

        return '//' . mb_strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '') . rtrim(rawurldecode($parts['path'] ?? ''), '/');
    }
}
