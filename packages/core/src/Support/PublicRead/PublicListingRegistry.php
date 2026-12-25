<?php

declare(strict_types=1);

namespace Capell\Core\Support\PublicRead;

use Capell\Core\Contracts\PublicRead\KeepsRecordsOutOfLists;
use Capell\Core\Contracts\PublicRead\KnowsWhetherRecordsStayOutOfLists;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Cache\PublicReadRequestMemo;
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

    public function answersFor(string $pageableType): bool
    {
        return $this->hasItem($pageableType);
    }

    /**
     * Whether any record stays out of lists now. A type that cannot say, or
     * whose answer cannot be read, counts as yes.
     */
    public function anyStayOutOfLists(?int $siteId = null): bool
    {
        return array_any($this->allItems(), static function (KeepsRecordsOutOfLists $records) use ($siteId): bool {
            if (! $records instanceof KnowsWhetherRecordsStayOutOfLists) {
                return true;
            }

            try {
                return resolve(PublicReadRequestMemo::class)->remember(
                    sprintf('any-stay-out-of-lists:%s:%s', $records->pageableType(), $siteId ?? '*'),
                    static fn (): bool => $records->anyStayOutOfLists($siteId),
                );
            } catch (Throwable $throwable) {
                report($throwable);

                return true;
            }
        });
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
     * lists hold only addresses, so those are looked up together. An address
     * without a row of its own belongs to the nearest record above it, which
     * can answer there, such as an event at one of its dates.
     *
     * @param  list<PublicPageReadCandidateData>  $candidates
     * @return array<int, array{string, int|string}>
     */
    private function records(array $candidates): array
    {
        $records = [];
        $addresses = [];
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

            $addresses[$position] = $address;

            // A domain may have a path of its own, which the stored address leaves out.
            $segments = explode('/', trim((string) parse_url($address, PHP_URL_PATH), '/'));

            while ($segments !== []) {
                for ($length = count($segments); $length > 0; $length--) {
                    $paths['/' . implode('/', array_slice($segments, 0, $length))] = true;
                }

                array_shift($segments);
            }
        }

        $stored = [];

        foreach (array_chunk(array_map(strval(...), array_keys($paths)), self::ADDRESSES_PER_QUERY) as $chunk) {
            $pageUrls = PageUrl::query()
                ->with('siteDomain')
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

                $type = (string) $pageUrl->pageable_type;

                if ($address !== null && (! isset($stored[$address]) || $this->hasItem($type))) {
                    $stored[$address] = [$type, (int) $pageUrl->pageable_id, $pageUrl->url === '/'];
                }
            }
        }

        foreach ($addresses as $position => $address) {
            $above = $address;

            // Every address is below the home page, so that one counts only as itself.
            while ((! isset($stored[$above]) || ($stored[$above][2] && $above !== $address)) && strrpos($above, '/') > 1) {
                $above = substr($above, 0, strrpos($above, '/'));
            }

            $record = $stored[$above] ?? null;

            if ($record !== null && $this->hasItem($record[0]) && (! $record[2] || $above === $address)) {
                $records[$position] = [$record[0], $record[1]];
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
