<?php

declare(strict_types=1);

namespace Capell\Frontend\Actions;

use Capell\Core\Support\Security\PublicStructuredDataScrubber;
use Capell\Frontend\Data\HeadMetadataData;
use Capell\Frontend\Support\Render\HeadMetadataRegistry;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildHeadMetadataAction
{
    use AsFake;
    use AsObject;

    public function __construct(
        private readonly HeadMetadataRegistry $registry,
        private readonly PublicStructuredDataScrubber $scrubber,
    ) {}

    /**
     * @param  array<int, string>  $robots
     * @param  array<string, string|array<string, mixed>>  $legacy  values from head hooks and authored tags (such as the SEO Suite), which replace the defaults
     * @param  list<array{name: string, url: ?string}>  $breadcrumbs  the page's trail from the top, ending with the page itself
     */
    public function handle(string $title, ?string $description, ?string $url, ?string $siteName, array $robots, bool $isError, array $legacy = [], ?string $image = null, ?string $digitalSourceType = null, ?string $siteUrl = null, array $breadcrumbs = []): HeadMetadataData
    {
        $description = strip_tags($description ?? '');
        $siteName = strip_tags($siteName ?? '');
        $url ??= '';
        $siteUrl = $siteUrl === null || trim($siteUrl) === '' ? '' : rtrim(trim($siteUrl), '/') . '/';
        $websiteId = $siteUrl === '' ? null : $siteUrl . '#website';
        $breadcrumbList = $isError || $url === '' ? null : $this->breadcrumbList($url, $breadcrumbs);
        $image = trim($image ?? '');
        $legacyRobots = $legacy['robots'] ?? '';
        unset($legacy['robots']);
        $pageRobots = $isError ? 'noindex' : implode(', ', $robots);
        $mergedRobots = HeadMetadataRegistry::mergeRobots($pageRobots, is_string($legacyRobots) ? $legacyRobots : '');

        $values = $this->registry->apply(array_replace([
            'og:title' => $title,
            'og:description' => $description,
            'og:type' => 'website',
            'og:url' => $url,
            'og:site_name' => $siteName,
            'twitter:card' => $image === '' ? 'summary' : 'summary_large_image',
            'twitter:title' => $title,
            'twitter:description' => $description,
            ...($image === '' ? [] : ['og:image' => $image, 'twitter:image' => $image]),
            'robots' => $mergedRobots === '' ? 'index, follow' : $mergedRobots,
            'jsonld:WebSite' => array_filter(['@type' => 'WebSite', '@id' => $websiteId, 'name' => $siteName, 'url' => $siteUrl], static fn (mixed $value): bool => $value !== null && $value !== ''),
            'jsonld:WebPage' => array_filter([
                '@type' => 'WebPage',
                '@id' => $url === '' ? null : $url . '#webpage',
                'name' => $title,
                'description' => $description,
                'url' => $url,
                'isPartOf' => $websiteId === null ? null : ['@id' => $websiteId],
            ], static fn (mixed $value): bool => $value !== null),
            ...($breadcrumbList === null ? [] : ['jsonld:BreadcrumbList' => $breadcrumbList]),
        ], $legacy));

        // Link the page to the default trail only while that trail is still the one being output.
        if ($breadcrumbList !== null && is_array($values['jsonld:WebPage']) && ($values['jsonld:BreadcrumbList'] ?? null) === $breadcrumbList) {
            $values['jsonld:WebPage']['breadcrumb'] = ['@id' => $breadcrumbList['@id']];
        }

        if ($url === '') {
            unset($values['og:url']);
            if (is_array($values['jsonld:WebPage'])) {
                unset($values['jsonld:WebPage']['url']);
            }
        }

        // Added after the merge so an authored WebPage node keeps the site's AI disclosure.
        if ($digitalSourceType !== null && is_array($values['jsonld:WebPage'])) {
            $values['jsonld:WebPage']['digitalSourceType'] = $digitalSourceType;
        }

        $graph = [$values['jsonld:WebSite'], $values['jsonld:WebPage'], $values['jsonld:BreadcrumbList'] ?? []];
        unset($values['jsonld:WebSite'], $values['jsonld:WebPage'], $values['jsonld:BreadcrumbList']);

        // Contributors assemble these values, so the leak policy runs here rather
        // than trusting each one.
        $meta = $this->scrubber->scrubMeta(array_filter($values, is_string(...)));
        $graph = array_values(array_map(
            fn (mixed $node): array => is_array($node) ? $this->scrubber->scrubGraph($node) : [],
            $graph,
        ));

        return new HeadMetadataData($meta, array_values(array_filter($graph, static fn (array $node): bool => $node !== [])));
    }

    /**
     * @param  list<array{name: string, url: ?string}>  $breadcrumbs
     * @return array<string, mixed>|null
     */
    private function breadcrumbList(string $url, array $breadcrumbs): ?array
    {
        $elements = [];
        $lastIndex = count($breadcrumbs) - 1;

        foreach (array_values($breadcrumbs) as $index => $breadcrumb) {
            $name = trim(strip_tags($breadcrumb['name']));
            $item = $breadcrumb['url'] === null || trim($breadcrumb['url']) === '' ? null : trim($breadcrumb['url']);
            if ($name === '') {
                continue;
            }

            if ($item === null && $index !== $lastIndex) {
                continue;
            }

            $elements[] = array_filter([
                '@type' => 'ListItem',
                'position' => count($elements) + 1,
                'name' => $name,
                'item' => $item,
            ], static fn (mixed $value): bool => $value !== null);
        }

        if (count($elements) < 2) {
            return null;
        }

        return ['@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumb', 'itemListElement' => $elements];
    }
}
