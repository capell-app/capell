<?php

declare(strict_types=1);

namespace Capell\Core\Support\SiteSpec;

use Capell\Core\Data\SiteSpec\CapellSiteSpecPageData;
use Capell\Core\Models\Language;
use Capell\Core\Support\Publishing\PublishSentinel;

/** Builds the page data a SiteSpec page is created from, private by default. */
final class SiteSpecPageDataFactory
{
    /** The body of the "Coming soon" home page a private import publishes in place of the spec's first page. */
    public const string PLACEHOLDER_CONTENT = '<h1>Coming soon</h1><p>This site is being prepared.</p>';

    /** @return array<string, mixed> */
    public static function make(CapellSiteSpecPageData $page, Language $language, bool $first, bool $public): array
    {
        $content = SiteSpecPageContent::body($page);

        if (! $public && $first) {
            $content = self::PLACEHOLDER_CONTENT;
        }

        return [
            'name' => $page->name,
            // Set only when the stored body is blocks, so the page reads it as blocks whatever its page type's default.
            'content_structure_override' => is_array($content) ? 'blocks' : null,
            'type_key' => $page->pageType,
            'layout_key' => $first ? 'home' : 'default',
            'visible_from' => $public || $first ? now()->subDay()->toDateString() : PublishSentinel::draftValue()->toDateString(),
            'meta' => ! $public && $first
                ? ['noindex' => true, 'robots' => 'noindex,nofollow']
                : array_merge($page->meta, ['visibility' => $page->visibility, 'noindex' => ! $public], $public ? [] : ['robots' => 'noindex,nofollow']),
            'translations' => [$language->code => [
                'title' => ! $public && $first ? 'Coming soon' : $page->title,
                'content' => $content,
                'summary' => ! $public && $first ? 'This site is being prepared.' : $page->description,
                'slug' => ltrim($page->slug, '/'),
                'meta' => ! $public && $first
                    ? ['title' => 'Coming soon', 'description' => 'This site is being prepared.', 'robots' => 'noindex,nofollow']
                    : array_merge(['description' => $page->description, 'robots' => 'index,follow'], $page->meta, $public ? [] : ['robots' => 'noindex,nofollow']),
            ]],
        ];
    }
}
