<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\ListKit;

/** Reads the list kit's tiles back out of rendered HTML, as a person sees them. */
final class RenderedListKitTiles
{
    /**
     * Label => count, in page order.
     *
     * @return array<string, string>
     */
    public static function counts(string $html): array
    {
        return array_map(static fn (array $tile): string => $tile['value'], self::read($html));
    }

    /**
     * The query string the tile with this label links to.
     *
     * @return array<int|string, mixed>
     */
    public static function linkQuery(string $html, string $label): array
    {
        $url = self::read($html)[$label]['url'] ?? '';
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    /** @return array<string, array{value: string, url: string}> */
    private static function read(string $html): array
    {
        preg_match_all(
            '/<(?:a|div)\b([^>]*)>\s*<div class="fi-wi-stats-overview-stat-content">.*?fi-wi-stats-overview-stat-label">\s*(.*?)\s*<.*?fi-wi-stats-overview-stat-value">\s*(.*?)\s*</s',
            $html,
            $matches,
            PREG_SET_ORDER,
        );

        $tiles = [];

        foreach ($matches as $match) {
            preg_match('/href="([^"]*)"/', $match[1], $href);
            $tiles[html_entity_decode($match[2])] = [
                'value' => html_entity_decode($match[3]),
                'url' => html_entity_decode($href[1] ?? ''),
            ];
        }

        return $tiles;
    }
}
